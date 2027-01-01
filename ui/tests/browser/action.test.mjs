import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    defaultFooter,
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

test('a direct action can mark several fields, a group and the whole form until corrected', async (context) => {
    const field = surfaceField('settings.delivery')
    let calls = 0
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json:
                    ++calls === 1
                        ? {
                              result: null,
                              errors: {
                                  name: 'Check both names.',
                                  other: 'Check both names.',
                                  delivery: 'Check delivery.',
                                  order: 'Review the order.',
                              },
                          }
                        : { result: null },
            }),
        {
            state: { name: 'Ada', other: 'Ada' },
            component: [
                {
                    type: 'section',
                    key: 'settings.delivery',
                    props: { heading: 'Delivery' },
                    schema: [
                        field,
                        {
                            ...field,
                            key: 'settings.delivery.other',
                            props: {
                                ...field.props,
                                name: 'other',
                                label: 'Other name',
                            },
                        },
                    ],
                },
                {
                    type: 'button',
                    key: 'settings.check',
                    props: {
                        label: 'Check order',
                        action: { method: 'action', writing: true },
                    },
                },
            ],
        },
    )
    const check = page.getByRole('button', { name: 'Check order' })
    await check.click()
    const summary = page.locator('.fi-fo-actions-error')
    // The summary lists only the error that no field or group displays.
    await expect(summary).toHaveText('Review the order.')
    await expect(page.getByText('Check delivery.')).toHaveCount(1)
    for (const input of await page.getByRole('textbox').all()) {
        await expect(input).toHaveAccessibleDescription('Check both names.')
    }
    await page.getByLabel('Other name').fill('Grace')
    await check.click()
    await expect(summary).toBeEmpty()
    await expect(page.getByText('Check delivery.')).toHaveCount(0)
})

test('a known failure permits correction but partial success stops the confirmed action without redirecting', async (context) => {
    let attempts = 0
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json:
                    ++attempts === 1
                        ? {
                              result: null,
                              outcome: 'failure',
                              message: 'Order not saved.',
                          }
                        : {
                              result: null,
                              outcome: 'partialSuccess',
                              message: 'Order saved. Receipt not sent.',
                          },
            }),
        {
            inForm: false,
            component: confirmedButton(
                'place',
                {
                    label: 'Place order',
                    action: { method: 'action', writing: true },
                    successRedirectUrl: '#success',
                    failureRedirectUrl: '#failed',
                },
                {
                    props: {
                        heading: 'Place order?',
                        submitActionLabel: 'Confirm',
                    },
                },
            ),
        },
    )
    const trigger = page.getByRole('button', { name: 'Place order' })
    await trigger.click()
    const dialog = page.getByRole('alertdialog')
    const confirm = dialog.getByRole('button', { name: 'Confirm' })
    await confirm.click()
    await expect(
        page.getByRole('listitem', { name: 'Order not saved.' }),
    ).toBeVisible()
    await expect(confirm).toBeEnabled()
    await confirm.click()
    await expect(
        page.getByRole('listitem', { name: 'Order saved. Receipt not sent.' }),
    ).toBeVisible()
    await expect(confirm).toBeDisabled()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(trigger).toBeDisabled()
    assert.equal(attempts, 2)
    assert.equal(new URL(page.url()).hash, '')
})

for (const { editor, response, warning, formOwned } of [
    { editor: false, response: { result: null }, warning: /couldn't confirm/ },
    {
        editor: true,
        formOwned: true,
        response: {
            result: null,
            outcome: 'partialSuccess',
            message: 'Order saved. Receipt not sent.',
        },
        warning: /Receipt not sent/,
    },
    {
        editor: false,
        response: {
            result: null,
            outcome: 'partialSuccess',
            message: 'Order saved. Receipt not sent.',
        },
        warning: /Receipt not sent/,
    },
    {
        editor: true,
        response: {
            result: null,
            outcome: 'unknown',
            message: 'Check receipt delivery.',
        },
        warning: /Check receipt delivery/,
    },
    {
        editor: true,
        response: {
            result: null,
            conflict: { fields: [{ path: 'name', token: 'compare' }] },
        },
        warning: /This form needs to be reloaded/,
    },
    {
        editor: true,
        response: {
            result: null,
            conflict: { fields: [], reason: 'unavailable' },
        },
        warning: /Record unavailable/,
    },
    {
        editor: true,
        response: {
            result: null,
            submitted: { state: {}, schema: [] },
            completion: { close: true },
        },
        warning: /saved.*reload/i,
    },
]) {
    const result =
        response.outcome ??
        (response.conflict?.reason ||
            (response.conflict ? 'a conflict' : 'a completed write'))
    test(`a broken owner refresh preserves ${result} for ${editor ? 'an editor' : 'a direct action'}`, async (context) => {
        const action = editor
            ? modalButton('settings.place', { label: 'Place order' })
            : {
                  type: 'button',
                  key: 'settings.place',
                  props: {
                      label: 'Place order',
                      action: { method: 'action', writing: true },
                  },
              }
        if (editor) {
            action.surfaces.modal.content = surfaceContent()
            if (response.conflict) {
                const form = action.surfaces.modal.content.schema[0]
                form.props.editBaseline = 'original'
                form.props.state = { name: 'Local draft' }
                form.schema = [surfaceField('editor')]
            }
        }
        action.props.successRedirectUrl = '#success'
        action.props.failureRedirectUrl = '#failure'
        const field = surfaceField('settings')
        const cyclic = {
            ...field,
            expressions: {
                type: {
                    if: [
                        { eq: [{ state: 'name' }, { value: '12' }] },
                        { value: 'numeric' },
                        { value: 'text' },
                    ],
                },
            },
        }
        const page = await renderRepeater(
            context,
            (route) =>
                route.fulfill({
                    json: {
                        ...(editor ? { result: response } : response),
                        schema: [cyclic, action],
                    },
                }),
            {
                inForm: false,
                component: {
                    type: 'form',
                    key: 'settings',
                    props: { state: { name: '12' }, submitActionLabel: 'Save' },
                    surfaces: formOwned ? action.surfaces : undefined,
                    schema: [
                        field,
                        formOwned
                            ? {
                                  type: 'surface-launcher',
                                  key: 'settings.launcher',
                                  props: { ownerKey: 'settings' },
                              }
                            : action,
                    ],
                },
            },
        )
        const trigger = page.getByRole('button', {
            name: formOwned ? 'Open custom surface' : 'Place order',
        })
        await trigger.click()
        const submit = editor
            ? page.getByRole('button', { name: 'Apply' })
            : trigger
        if (editor) await submit.click()
        await expect(
            (editor ? page.getByRole('dialog') : page).getByText(warning),
        ).toBeVisible()
        if (response.conflict?.reason === 'unavailable') {
            await expect(
                page.getByRole('dialog').getByRole('textbox'),
            ).toHaveCount(0)
        } else {
            await expect(submit).toBeDisabled()
            if (response.conflict)
                await expect(
                    page.getByRole('dialog').getByRole('textbox'),
                ).toHaveValue('Local draft')
        }
        assert.equal(new URL(page.url()).hash, '')
    })
}

test('a background action keeps its status outside a closed menu after remounting', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json:
                    route.request().postDataJSON().method === 'actionResult'
                        ? { result: { id: 'sync-1', outcome: 'failure' } }
                        : {
                              result: null,
                              outcome: 'accepted',
                              requestId: 'sync-1',
                          },
            }),
        {
            inForm: false,
            component: {
                type: 'conditional',
                props: {},
                schema: [
                    {
                        type: 'action-group',
                        props: { label: 'More' },
                        schema: [
                            {
                                type: 'button',
                                key: 'sync',
                                props: {
                                    label: 'Sync',
                                    action: { method: 'action', writing: true },
                                },
                            },
                        ],
                    },
                ],
            },
        },
    )
    await page.getByRole('button', { name: 'More' }).press('Enter')
    await page.getByRole('menuitem', { name: 'Sync' }).press('Enter')
    const check = page.getByRole('button', { name: 'Check status' })
    await expect(check).toBeVisible()
    const toggle = page.getByRole('button', { name: 'Toggle content' })
    await toggle.click()
    await expect(check).toHaveCount(0)
    await toggle.click()
    await check.press('Enter')
    await expect(
        page.getByRole('listitem', { name: 'Failed', includeHidden: true }),
    ).toBeVisible()
})

test('an uncommitted acceptance keeps its receipt to check', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json:
                    route.request().postDataJSON().method === 'actionResult'
                        ? { result: { id: 'sync-1', outcome: 'success' } }
                        : {
                              result: null,
                              outcome: 'unknown',
                              message:
                                  'The transaction has not committed yet. Check the result before continuing.',
                              requestId: 'sync-1',
                          },
            }),
        {
            inForm: false,
            component: {
                type: 'button',
                key: 'sync',
                props: {
                    label: 'Sync',
                    action: { method: 'action', writing: true },
                },
            },
        },
    )
    await page.getByRole('button', { name: 'Sync' }).click()
    await expect(
        page.getByText('The transaction has not committed yet.'),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Check status' }).click()
    await expect(
        page.getByRole('listitem', { name: 'Completed', includeHidden: true }),
    ).toBeVisible()
})

for (const modal of [false, true]) {
    test(`checking accepted ${modal ? 'modal' : 'direct'} work never submits again`, async (context) => {
        const action = modalButton('settings.sync', { label: 'Sync projects' })
        if (modal) {
            action.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
                surfaceField(),
            ])
        } else {
            delete action.surfaces
            delete action.props.surface
            action.props.action = { method: 'action', writing: true }
        }
        action.props.successRedirectUrl = '#success'
        const requests = []
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const accepted = {
            result: null,
            outcome: 'accepted',
            requestId: 'sync-1',
        }
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (requests.length === 1)
                    return route.fulfill({
                        json: modal ? { result: accepted } : accepted,
                    })
                await release.promise
                if (requests.length === 2) return route.fulfill({ status: 403 })
                return route.fulfill({
                    json: {
                        result: {
                            id: 'sync-1',
                            outcome:
                                requests.length === 3
                                    ? 'accepted'
                                    : 'partialSuccess',
                        },
                    },
                })
            },
            { state: {}, component: action },
        )
        const trigger = page.getByRole('button', { name: 'Sync projects' })
        await trigger.click()
        if (modal) await page.getByRole('button', { name: 'Apply' }).click()
        const check = page.getByRole('button', { name: 'Check status' })
        await expect(check).toBeVisible()
        await expect(
            page.getByRole('listitem', {
                name: 'Accepted',
                includeHidden: true,
            }),
        ).toBeVisible()
        await expect(trigger).toBeDisabled()
        await check.press('Enter')
        await expect(
            page.getByRole('button', { name: 'Checking…' }),
        ).toBeDisabled()
        release.resolve()
        await expect(
            page.getByRole('listitem', {
                name: 'Unable to check the status',
                includeHidden: true,
            }),
        ).toBeVisible()
        await expect(check).toBeFocused()
        await check.click()
        await expect(
            page.getByRole('listitem', {
                name: 'Still processing',
                includeHidden: true,
            }),
        ).toBeVisible()
        await expect(check).toBeFocused()
        await check.press('Enter')
        await expect(
            page.getByRole('listitem', {
                name: 'Completed in part',
                includeHidden: true,
            }),
        ).toBeVisible()
        await expect(check).toHaveCount(0)
        assert.equal(new URL(page.url()).hash, '')
        assert.equal(requests.length, 4)
        for (const request of requests.slice(1)) {
            assert.equal(request.method, 'actionResult')
            assert.deepEqual(request.arguments, { requestId: 'sync-1' })
        }
    })
}

for (const editor of [false, true]) {
    test(`a dropped ${editor ? 'modal' : 'direct'} retryable action response checks its receipt without repeating the write`, async (context) => {
        const action = editor
            ? modalButton('settings.place', { label: 'Place order' })
            : {
                  type: 'button',
                  key: 'settings.place',
                  props: {
                      label: 'Place order',
                      action: { method: 'action', writing: true },
                  },
              }
        if (editor)
            action.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
                surfaceField(),
            ])
        action.props.retryable = true
        action.props.successNotificationTitle = 'Order placed'
        action.props.successRedirectUrl = '#placed'
        const calls = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                calls.push(request)
                if (request.method !== 'actionResult') return route.abort()
                return route.fulfill({
                    json: {
                        result: {
                            id: request.arguments.requestId,
                            outcome: 'success',
                        },
                    },
                })
            },
            { state: {}, component: action },
        )
        const trigger = page.getByRole('button', { name: 'Place order' })
        await trigger.click()
        const submit = editor
            ? page.getByRole('button', { name: 'Apply' })
            : trigger
        if (editor) await submit.click()
        await expect(
            page
                .getByRole('status')
                .filter({ hasText: /The action completed\./ }),
        ).toBeVisible()
        await expect(submit).toBeDisabled()
        await expect(page.locator('.fi-action-notification')).toHaveCount(0)
        assert.equal(new URL(page.url()).hash, '')
        assert.deepEqual(
            calls.map(({ method }) => method),
            [editor ? 'applySurface' : 'action', 'actionResult'],
        )
        const args = calls[0].arguments
        const id = (editor ? args.mount : args).requestId
        assert.ok(id)
        assert.deepEqual(calls[1].arguments, { requestId: id })
    })
}

test('a dropped editor response preserves the draft and blocks Enter and the footer without failing the owner', async (context) => {
    const action = modalButton('settings.place', { label: 'Place order' })
    action.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    action.props.failureRedirectUrl = '#failed'
    action.props.successNotificationTitle = 'All done'
    let attempts = 0
    const page = await renderRepeater(
        context,
        (route) =>
            ++attempts === 1 ? route.fulfill({ status: 422 }) : route.abort(),
        { state: {}, component: action },
    )
    const trigger = page.getByRole('button', { name: 'Place order' })
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox').fill('Grace')
    const submit = dialog.getByRole('button', { name: 'Apply' })
    await submit.click()
    await expect(dialog.getByRole('alert')).toContainText(/try again/i)
    await expect(page).toHaveURL(/#failed$/)
    await page.evaluate(() => history.replaceState(null, '', '/'))
    await submit.click()
    await expect(dialog.getByRole('alert')).toContainText("couldn't confirm")
    await expect(dialog.getByRole('textbox')).toHaveValue('Grace')
    await expect(submit).toBeDisabled()
    await dialog.getByRole('textbox').press('Enter')
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(trigger).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Save' })).toBeEnabled()
    await expect(page.locator('body')).not.toContainText(/All done|try again/i)
    assert.equal(new URL(page.url()).hash, '')
    assert.equal(attempts, 2)
})

test('an uncertain nested action stays blocked when its parent reopens, without blocking a sibling', async (context) => {
    const editors = ['First', 'Second'].map((label) => {
        const editor = modalButton(`settings.${label}`, { label })
        editor.surfaces.modal.content = surfaceContent({}, [
            {
                type: 'button',
                key: 'editor.send',
                props: {
                    label: 'Send receipt',
                    action: { method: 'action', writing: true },
                },
            },
        ])
        return editor
    })
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: { result: null } }),
        {
            state: {},
            component: editors,
        },
    )
    const first = page.getByRole('button', { name: 'First' })
    const send = page.getByRole('button', { name: 'Send receipt' })
    const cancel = page.getByRole('button', { name: 'Cancel' })
    await first.click()
    await send.click()
    await expect(page.getByText(/couldn't confirm/)).toBeVisible()
    await expect(send).toBeDisabled()
    await cancel.click()
    await first.click()
    await expect(send).toBeDisabled()
    await cancel.click()
    await page.getByRole('button', { name: 'Second' }).click()
    await expect(send).toBeEnabled()
})

test('`refreshForm()` runs only on success and can retry the read without repeating the write', async (context) => {
    const requests = []
    const schema = [
        surfaceField('settings'),
        {
            type: 'button',
            key: 'settings.publish',
            props: {
                label: 'Publish',
                action: { method: 'action', writing: true },
                refreshForm: { form: true, only: ['name'] },
                successRedirectUrl: '#published',
                failureRedirectUrl: '#failed',
            },
        },
        {
            type: 'button',
            key: 'settings.refresh',
            props: {
                label: 'Refresh status',
                refreshForm: { form: true, only: ['status'] },
            },
        },
    ]
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            if (requests.length === 1)
                return route.fulfill({
                    json: { result: null, outcome: 'halt' },
                })
            if (requests.length === 2)
                return route.fulfill({ json: { result: null } })
            if (requests.length === 3) return route.fulfill({ status: 503 })
            return route.fulfill({
                json: {
                    result: null,
                    schema,
                    state: {
                        name: requests.length === 4 ? 'Original' : 'Published',
                    },
                    editBaseline: 'latest',
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Original' },
                    editBaseline: 'original',
                    submitActionLabel: null,
                },
                schema,
            },
        },
    )
    const publish = page.getByRole('button', { name: 'Publish' })
    await publish.click()
    await expect(publish).toBeEnabled()
    assert.equal(requests.length, 1)
    await publish.click()
    await expect(page.getByText('This form may be out of date.')).toBeVisible()
    await expect(page).toHaveURL(/#published$/)
    const status = page.getByRole('button', { name: 'Refresh status' })
    await status.click()
    await expect(status).toBeEnabled()
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(page.getByRole('textbox')).toHaveValue('Published')
    assert.deepEqual(
        requests.map(({ method }) => method),
        [
            'action',
            'action',
            'filament:refreshForm',
            'filament:refreshForm',
            'filament:refreshForm',
        ],
    )
    assert.deepEqual(requests[2].arguments, { only: ['name'] })
    assert.deepEqual(requests[3].arguments, { only: ['status'] })
    assert.deepEqual(requests[4].arguments, { only: ['name'] })
})

test('a grouped footer refresh reads the primary modal form without submitting it', async (context) => {
    const editor = modalButton('edit')
    const content = surfaceContent({ name: 'Original' }, [surfaceField()])
    content.schema[0].props.editBaseline = 'opening'
    content.schema[1].schema.push({
        type: 'action-group',
        key: 'footer.tools',
        props: { label: 'Tools' },
        schema: [
            {
                type: 'button',
                key: 'footer.tools.refresh',
                props: { label: 'Refresh', refreshForm: { form: true } },
            },
        ],
    })
    editor.surfaces.modal.content = content
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json: {
                    result: {
                        result: null,
                        state: { name: 'Updated' },
                        editBaseline: 'latest',
                        schema: [surfaceField()],
                    },
                },
            })
        },
        { inForm: false, component: editor },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    await page.getByRole('button', { name: 'Tools' }).click()
    await page.getByRole('menuitem', { name: 'Refresh' }).click()
    await expect(page.getByRole('dialog').getByRole('textbox')).toHaveValue(
        'Updated',
    )
    expect(requests).toMatchObject([
        {
            component: 'edit',
            method: 'readSurface',
            arguments: {
                request: {
                    component: 'editor',
                    method: 'filament:refreshForm',
                    editBaseline: 'opening',
                },
            },
        },
    ])
})

test('a completed action never refreshes a new form mounted under the old key', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const requests = []
    const page = await renderRepeater(
        context,
        async (route) => {
            requests.push(route.request().postDataJSON().method)
            await release.promise
            return route.fulfill({ json: { result: null } })
        },
        {
            inForm: false,
            component: {
                type: 'section',
                props: { heading: 'Details' },
                schema: [
                    {
                        type: 'button',
                        key: 'publish',
                        props: {
                            label: 'Publish',
                            action: { method: 'action', writing: true },
                            refreshForm: { form: 'details.editor' },
                            successRedirectUrl: '#published',
                            failureRedirectUrl: '#failed',
                        },
                    },
                    {
                        type: 'conditional',
                        props: {},
                        schema: [
                            {
                                type: 'form',
                                key: 'details.editor',
                                props: {
                                    state: { name: 'Original' },
                                    editBaseline: 'opening',
                                    submitActionLabel: null,
                                },
                                schema: [surfaceField('details.editor')],
                            },
                        ],
                    },
                ],
            },
        },
    )
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect.poll(() => requests).toEqual(['action'])
    const toggle = page.getByRole('button', { name: 'Toggle content' })
    await toggle.click()
    await expect(page.getByRole('textbox')).toHaveCount(0)
    await toggle.click()
    await page.getByRole('textbox').fill('New draft')
    release.resolve()
    await expect(page).toHaveURL(/#published$/)
    await expect(page.getByRole('textbox')).toHaveValue('New draft')
    assert.deepEqual(requests, ['action'])
})

test('an action can retry a direct failure with confirmation after the draft changes', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return requests.length === 1
                ? route.fulfill({ status: 403, json: {} })
                : route.fulfill({ json: { result: 'Available' } })
        },
        {
            state: { name: 'Public' },
            component: {
                type: 'section',
                props: { heading: 'Availability' },
                schema: [
                    surfaceField('settings'),
                    {
                        ...confirmedButton(
                            'settings.check',
                            {
                                label: 'Check availability',
                                action: { method: 'action', writing: false },
                            },
                            {
                                props: {
                                    heading: 'Check private listing?',
                                    submitActionLabel: 'Check',
                                    cancelActionLabel: 'Cancel',
                                },
                            },
                        ),
                        expressions: {
                            requiresConfirmation: {
                                eq: [{ state: 'name' }, { value: 'Private' }],
                            },
                        },
                    },
                ],
            },
        },
    )
    const button = page.getByRole('button', {
        name: 'Check availability',
        exact: true,
    })
    const errors = page
        .getByRole('listitem')
        .filter({ hasText: "aren't allowed" })
    await button.click()
    await expect(errors).toBeVisible()
    await expect(button).toBeEnabled()
    await page.getByRole('textbox').fill('Private')
    await expect(button).toHaveAttribute('aria-haspopup', 'dialog')
    await button.click()
    const dialog = page.getByRole('alertdialog', {
        name: 'Check private listing?',
    })
    await expect(dialog).toBeVisible()
    assert.equal(requests.length, 1)
    await dialog.getByRole('button', { name: 'Check' }).click()
    await expect(dialog).toHaveCount(0)
    await expect(errors).toHaveCount(1)
    assert.equal(requests.length, 2)
    assert(
        requests.every(
            ({ component, method, updated }) =>
                component === 'settings.check' &&
                method === 'action' &&
                updated === undefined,
        ),
    )
})

test('standalone schema buttons preserve link semantics, accessible icon names, disabled confirmations and failure recovery', async (context) => {
    const requests = []
    const confirmation = {
        props: {
            heading: 'Run command?',
            submitActionLabel: 'Run',
            cancelActionLabel: 'Cancel',
        },
    }
    const action = { method: 'action', writing: true }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return requests.length === 1
                ? route.fulfill({
                      status: 403,
                      json: { message: 'Internal secret' },
                  })
                : route.fulfill({ json: { result: 'Done' } })
        },
        {
            inForm: false,
            component: {
                type: 'section',
                props: { heading: 'Commands' },
                schema: [
                    confirmedButton(
                        'run',
                        { label: 'Run command', action },
                        confirmation,
                    ),
                    {
                        type: 'button',
                        props: {
                            label: 'Documentation',
                            trigger: 'link',
                            url: '/docs',
                        },
                    },
                    {
                        type: 'button',
                        props: {
                            label: 'Open documentation',
                            trigger: 'iconButton',
                            icon: 'heroicon-arrow-top-right-on-square',
                            url: '/docs',
                        },
                    },
                    confirmedButton(
                        'disabled',
                        {
                            label: 'Disabled',
                            disabled: true,
                            action,
                        },
                        confirmation,
                    ),
                    { type: 'button', hidden: true, props: {} },
                    {
                        type: 'button',
                        props: {
                            label: 'Unsafe URL',
                            url: 'javascript:alert(1)',
                        },
                    },
                ],
            },
        },
    )
    await expect(
        page.getByRole('link', { name: 'Documentation', exact: true }),
    ).toHaveAttribute('href', '/docs')
    await expect(
        page.getByRole('link', { name: 'Open documentation', exact: true }),
    ).toHaveAttribute('href', '/docs')
    await expect(page.getByRole('link', { name: 'Unsafe URL' })).toHaveCount(0)
    const disabled = page.getByRole('button', { name: 'Disabled', exact: true })
    await expect(disabled).toBeDisabled()
    await disabled.press('Enter')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    const trigger = page.getByRole('button', {
        name: 'Run command',
        exact: true,
    })
    await trigger.click()
    const dialog = page.getByRole('alertdialog')
    await expect(
        dialog.getByRole('button', { name: 'Cancel', exact: true }),
    ).toBeFocused()
    assert.equal(requests.length, 0)
    await dialog.getByRole('button', { name: 'Run', exact: true }).click()
    await expect(
        page.getByRole('listitem').filter({ hasText: "aren't allowed" }),
    ).toBeVisible()
    await expect(page.locator('body')).not.toContainText('Internal secret')
    await dialog.getByRole('button', { name: 'Run', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()
    assert.deepEqual(
        requests.map((request) => [
            request.component,
            request.method,
            request.state,
        ]),
        [
            ['run', 'action', {}],
            ['run', 'action', {}],
        ],
    )
})

test('a hidden label stays the accessible name beside a zero badge, and a failure redirects', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ status: 500, json: {} }),
        {
            inForm: false,
            component: {
                type: 'button',
                key: 'filter',
                props: {
                    label: 'Filter',
                    icon: 'heroicon-funnel',
                    hiddenLabel: true,
                    iconSize: 'sm',
                    badge: 0,
                    badgeColor: 'success',
                    failureRedirectUrl: '#failed',
                    action: { method: 'action', writing: false },
                },
            },
        },
    )
    // A visible badge joins the label in the name, so the name matches what sighted users read.
    const trigger = page.getByRole('button', { name: 'Filter 0', exact: true })
    await expect(trigger).toHaveText('0')
    await expect(trigger).toHaveClass(/fi-btn-icon-only/)
    await expect(trigger.locator('.fi-icon')).toHaveClass(/fi-size-sm/)
    await trigger.click()
    await expect(page).toHaveURL(/#failed$/)
})

test('a shortcut opens a confirmation and only success redirects', async (context) => {
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            calls.push(route.request().postDataJSON().arguments)
            return route.fulfill({
                json: {
                    result: 42,
                    outcome: ['halt', 'cancel'][calls.length - 1],
                    message:
                        calls.length === 1 ? 'Check your plan.' : undefined,
                },
            })
        },
        {
            inForm: false,
            component: confirmedButton(
                'publish',
                {
                    label: 'Publish',
                    keyBindings: ['ctrl+shift+p'],
                    arguments: { record: 7 },
                    successRedirectUrl: '#published',
                    action: { method: 'action', writing: false },
                },
                {
                    props: {
                        heading: 'Publish?',
                        submitActionLabel: 'Proceed',
                        cancelActionLabel: 'Cancel',
                    },
                },
            ),
        },
    )
    const trigger = page.getByRole('button', { name: 'Publish' })
    const proceed = page.getByRole('button', { name: 'Proceed' })
    await trigger.press('Control+Shift+p')
    await proceed.click()
    await expect(page.getByText('Check your plan.')).toBeVisible()
    await expect(proceed).toBeEnabled()
    assert.equal(new URL(page.url()).hash, '')
    await proceed.click()
    await expect(proceed).toBeHidden()
    assert.equal(new URL(page.url()).hash, '')
    assert.equal(
        await page.evaluate(() => window.openAction('publish', { record: 8 })),
        true,
    )
    await proceed.click()
    await expect(proceed).toBeHidden()
    assert.deepEqual(calls, [{ record: 7 }, { record: 7 }, { record: 8 }])
    await expect(page).toHaveURL(/#published$/)
})

test('a repeat submitter retains selected values without leaking its arguments to the primary submitter', async (context) => {
    const action = modalButton('invite')
    const field = surfaceField()
    const role = {
        ...field,
        key: 'editor.role',
        props: { ...field.props, name: 'role', label: 'Role' },
    }
    const content = surfaceContent({ name: '', role: 'Reader' }, [field, role])
    content.schema[1].schema.push({
        type: 'button',
        key: 'footer.repeat',
        props: {
            label: 'Repeat',
            submit: true,
            arguments: { repeat: true },
            resetFormAfterSubmit: ['role'],
        },
    })
    action.surfaces.modal.content = content
    action.props.arguments = { source: 'directory' }
    action.props.successNotificationTitle = 'Fallback'
    action.props.successRedirectUrl = '#fallback'
    let halted = false
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { mount, request } = route.request().postDataJSON().arguments
            if (!halted) {
                halted = true
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            outcome: 'halt',
                            message: 'Check your plan.',
                        },
                    },
                })
            }
            calls.push({ mount, state: request.state })
            return route.fulfill({
                json: {
                    notifications: [
                        {
                            title: `Invited ${request.state.name}`,
                            status: 'success',
                        },
                    ],
                    result: {
                        result: null,
                        actionSuccess: {
                            redirectUrl: `#member-${calls.length}`,
                        },
                        completion: { close: true },
                        submitted: {
                            state: request.state,
                            schema: [field, role],
                        },
                    },
                },
            })
        },
        { inForm: false, component: action },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    const name = page.getByLabel('Member name')
    await name.fill('Ada')
    await page.getByLabel('Role').fill('Editor')
    const repeat = page.getByRole('button', { name: 'Repeat', exact: true })
    await repeat.click()
    await expect(page.getByText('Check your plan.')).toBeVisible()
    await expect(name).toHaveValue('Ada')
    await expect(repeat).toBeFocused()
    await expect(page.locator('.fi-no-notification')).toHaveCount(0)
    await repeat.click()
    await expect(name).toHaveValue('')
    await expect(name).toBeFocused()
    await expect(page.getByText('Check your plan.')).toHaveCount(0)
    await expect(page.getByLabel('Role')).toHaveValue('Editor')
    await expect(
        page.getByRole('listitem', {
            name: 'Invited Ada',
            includeHidden: true,
        }),
    ).toBeVisible()
    assert.equal(new URL(page.url()).hash, '')
    await name.fill('Grace')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(name).toBeHidden()
    await expect(page).toHaveURL(/#member-2$/)
    await expect(
        page.getByRole('listitem', { name: 'Invited Grace' }),
    ).toBeVisible()
    await expect(page.getByText('Fallback')).toHaveCount(0)
    assert.deepEqual(calls, [
        {
            mount: { source: 'directory', repeat: true },
            state: { name: 'Ada', role: 'Editor' },
        },
        {
            mount: { source: 'directory' },
            state: { name: 'Grace', role: 'Editor' },
        },
    ])
})

test('a page form applies `actionSuccess` to the next draft without overwriting newer edits', async (context) => {
    const field = surfaceField('settings')
    const schema = [
        {
            ...field,
            key: 'settings.reference',
            props: {
                ...field.props,
                name: 'reference',
                label: 'Reference',
                readOnly: true,
            },
        },
        field,
        {
            ...field,
            key: 'settings.role',
            props: { ...field.props, name: 'role', label: 'Role' },
        },
        {
            ...field,
            key: 'settings.pin',
            props: { name: 'pin', label: 'PIN', type: 'password' },
        },
        {
            type: 'button',
            key: 'settings.repeat',
            props: { label: 'Repeat', submit: true, resetFormAfterSubmit: [] },
        },
    ]
    const release = Promise.withResolvers()
    const calls = []
    const page = await renderRepeater(
        context,
        async (route) => {
            const { state } = route.request().postDataJSON()
            calls.push(state)
            await release.promise
            return route.fulfill({
                json: {
                    notifications: [
                        { title: `Created ${state.name}`, status: 'success' },
                    ],
                    result: { actionSuccess: { redirectUrl: '#ignored' } },
                    submitted: { state, schema },
                    actionSuccess: {
                        redirectUrl: `#member-${calls.length}`,
                        preserve: {
                            name: 'Suggested name',
                            role: 'Editor',
                            ['__proto__']: { polluted: true },
                            constructor: 'unknown',
                        },
                    },
                },
            })
        },
        { component: schema, state: { name: '', role: 'Reader', pin: '' } },
    )
    const name = page.getByLabel('Member name')
    await name.fill('Ada')
    await page.getByLabel('PIN').fill('1234')
    await page.getByRole('button', { name: 'Repeat', exact: true }).click()
    await expect.poll(() => calls.length).toBe(1)
    await name.fill('Grace')
    await page.getByLabel('Role').focus()
    release.resolve()
    await expect(
        page.getByRole('listitem', { name: 'Created Ada' }),
    ).toBeVisible()
    await expect(page.getByLabel('Role')).toBeFocused()
    await expect(name).toHaveValue('Grace')
    await expect(page.getByLabel('Role')).toHaveValue('Editor')
    await expect(page.getByLabel('PIN')).toHaveValue('')
    assert.equal(new URL(page.url()).hash, '')
    await page.getByRole('button', { name: 'Repeat', exact: true }).click()
    await expect(name).toHaveValue('Suggested name')
    await expect(name).toBeFocused()
    assert.deepEqual(calls[1], { name: 'Grace', role: 'Editor', pin: '' })
    await name.fill('Linus')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page).toHaveURL(/#member-3$/)
    await expect(
        page.getByRole('listitem', { name: 'Created Linus' }),
    ).toHaveCount(1)
    await expect(name).toHaveValue('Linus')
})

for (const repeat of [true, false]) {
    test(`a detached ${repeat ? 'repeat' : 'primary'} submission shows a notification and ${repeat ? 'skips' : 'opens'} the replacement instead of redirecting`, async (context) => {
        const editor = modalButton('settings.invite')
        editor.props.successRedirectUrl = '#finished'
        editor.props.successNotificationTitle = 'Invitation prepared'
        const content = surfaceContent({ name: 'Ada' }, [surfaceField()])
        if (repeat) content.schema[1].schema[0].props.resetFormAfterSubmit = []
        editor.surfaces.modal.content = content
        const page = await renderRepeater(
            context,
            (route) =>
                route.fulfill({
                    json: {
                        notifications: repeat
                            ? undefined
                            : [{ title: 'Invited Ada', status: 'success' }],
                        schema: [
                            surfaceField('settings'),
                            reviewAction('settings.review'),
                        ],
                        result: {
                            result: 42,
                            actionSuccess: repeat
                                ? undefined
                                : { redirectUrl: '#member-42' },
                            replacement: { action: 'review' },
                            submitted: {
                                state: { name: 'Ada' },
                                schema: [surfaceField()],
                            },
                            completion: { close: true },
                        },
                    },
                }),
            { component: editor, state: { name: 'Team' } },
        )
        const trigger = page.locator('[data-fi-action="settings.invite"]')
        await trigger.click()
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Apply' })
            .click()
        await expect(trigger).toHaveCount(0)
        await expect(page.getByRole('alertdialog')).toHaveCount(repeat ? 0 : 1)
        await expect(
            page.getByRole('listitem', {
                name: repeat ? 'Invitation prepared' : 'Invited Ada',
                includeHidden: true,
            }),
        ).toBeVisible()
        assert.equal(new URL(page.url()).hash, '')
    })
}

test('a confirmed submit action in a page form submits the enclosing draft with its arguments', async (context) => {
    const calls = []
    const field = surfaceField('settings')
    // Named controls can shadow methods on the form element.
    field.props.extraInputAttributes = { id: 'closest' }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            calls.push(request)
            return route.fulfill({
                json: {
                    result: null,
                    submitted: { state: request.state, schema: [] },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Ada' },
                    submitActionLabel: null,
                    successNotification: { title: 'Saved' },
                },
                schema: [
                    field,
                    confirmedButton(
                        'settings.publish',
                        {
                            label: 'Publish',
                            submit: true,
                            arguments: { publish: true },
                        },
                        {
                            props: {
                                heading: 'Publish?',
                                submitActionLabel: 'Proceed',
                            },
                        },
                    ),
                ],
            },
        },
    )
    await page.getByRole('textbox').fill('Grace')
    await page.getByRole('textbox').press('Enter')
    await expect(
        page.getByRole('alertdialog', { name: 'Publish?' }),
    ).toBeVisible()
    assert.deepEqual(calls, [])
    await page.getByRole('button', { name: 'Proceed' }).click()
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Saved'])
    assert.equal(calls.length, 1)
    assert.equal(calls[0].component, 'settings')
    assert.equal(calls[0].method, 'submit')
    assert.deepEqual(calls[0].state, { name: 'Grace' })
    assert.deepEqual(calls[0].arguments, { publish: true })
})

for (const defaultFooter of [true, false]) {
    test(`Enter follows the submit action in a ${defaultFooter ? 'standard' : 'custom'} footer without bypassing confirmation`, async (context) => {
        const editor = modalButton('edit')
        const content = surfaceContent({ name: 'Ada' }, [surfaceField()])
        content.schema[1].schema[0] = confirmedButton(
            'footer.submit',
            { label: 'Publish', submit: true, arguments: { publish: true } },
            {
                props: {
                    heading: 'Publish?',
                    submitActionLabel: 'Proceed',
                    cancelActionLabel: 'Back',
                },
            },
        )
        // The action reports applying its form, so the form's own popup stays closed.
        content.schema[0].props.successNotification = { title: 'Saved' }
        editor.props.successNotificationTitle = 'Published'
        editor.surfaces.modal.defaultFooter = defaultFooter
        editor.surfaces.modal.content = content
        const calls = []
        const page = await renderRepeater(
            context,
            (route) => {
                const { mount, request } = route
                    .request()
                    .postDataJSON().arguments
                calls.push(mount)
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            submitted: {
                                state: request.state,
                                schema: [surfaceField()],
                            },
                            completion: { close: true },
                        },
                    },
                })
            },
            { inForm: false, component: editor },
        )
        await page.getByRole('button', { name: 'Edit' }).click()
        await page.getByRole('textbox').press('Enter')
        const confirmation = page.getByRole('alertdialog', { name: 'Publish?' })
        await expect(confirmation).toBeVisible()
        assert.deepEqual(calls, [])
        await confirmation.getByRole('button', { name: 'Proceed' }).click()
        await expect(page.getByRole('button', { name: 'Edit' })).toBeFocused()
        assert.deepEqual(calls, [{ publish: true }])
        await expect(
            page
                .getByRole('region', { name: 'Notifications' })
                .getByRole('listitem'),
        ).toHaveText(['Published'])
    })
}

test('Enter respects a customized form action before the modal footer', async (context) => {
    const editor = modalButton('edit')
    const content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
        {
            type: 'slot',
            key: 'editor.submitAction',
            props: { slot: 'submitAction' },
            schema: [
                {
                    ...confirmedButton(
                        'editor.submitAction.submit',
                        { label: 'Publish', submit: true },
                        { props: { heading: 'Publish?' } },
                    ),
                    hiddenWhen: { eq: [{ state: 'name' }, { value: 'Ada' }] },
                },
            ],
        },
    ])
    content.schema[1].schema[0].key = 'footer.submit'
    editor.surfaces.modal.content = content
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            calls.push(route.request().postDataJSON())
            return route.fulfill({ json: { result: null } })
        },
        { inForm: false, component: editor },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    const name = page.getByRole('textbox')
    await expect(page.getByRole('button', { name: 'Apply' })).toBeEnabled()
    await name.press('Enter')
    await name.fill('Grace')
    await name.press('Enter')
    await expect(
        page.getByRole('alertdialog', { name: 'Publish?' }),
    ).toBeVisible()
    assert.deepEqual(calls, [])
})

test('`openAction()` resolves the nearest dialog and can explicitly target the page', async (context) => {
    const details = (label) => {
        const action = modalButton('editor.details', { label })
        action.surfaces.modal.content = surfaceContent()
        return action
    }
    const editor = modalButton('edit')
    editor.surfaces.modal.content = surfaceContent({}, [
        details('Draft details'),
    ])
    const page = await renderRepeater(context, undefined, {
        inForm: false,
        strict: true,
        component: {
            type: 'section',
            props: { heading: 'Settings' },
            schema: [editor, details('Page details')],
        },
    })
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const draft = page.getByRole('button', { name: 'Draft details' })
    await expect(draft).toBeVisible()
    await page.evaluate(() => window.openAction('editor.details'))
    await expect(
        page.getByRole('dialog', { name: 'Draft details' }),
    ).toBeVisible()
    assert.equal(
        await page.evaluate(() => window.openAction('editor.details')),
        false,
    )
    await page.keyboard.press('Escape')
    await expect(draft).toBeVisible()
    await page.evaluate(() =>
        window.openAction('editor.details', {}, { scope: 'page' }),
    )
    await expect(
        page.getByRole('dialog', { name: 'Page details' }),
    ).toBeVisible()
})

test('parent validation blocks direct and modal actions and preserves the editor', async (context) => {
    const edit = modalButton('settings.edit')
    edit.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    edit.props.successNotificationTitle = 'Published'
    const page = await renderRepeater(
        context,
        (route) => {
            const { method, state } = route.request().postDataJSON()
            const apply = method === 'applySurface'
            if (state.name === 'Team')
                return route.fulfill({ json: { result: null, errors: {} } })
            return route.fulfill({
                json: {
                    errors: { name: 'A team is required.' },
                    ...(apply
                        ? { result: { result: null, outcome: 'halt' } }
                        : { result: null, outcome: 'halt' }),
                },
            })
        },
        {
            state: { name: '' },
            component: {
                type: 'section',
                props: { heading: 'Team' },
                schema: [
                    surfaceField('settings'),
                    edit,
                    confirmedButton(
                        'settings.confirm',
                        {
                            label: 'Review',
                            action: { method: 'action', writing: true },
                        },
                        {
                            props: {
                                heading: 'Review?',
                                submitActionLabel: 'Proceed',
                                cancelActionLabel: 'Cancel',
                            },
                        },
                    ),
                    {
                        type: 'button',
                        key: 'settings.publish',
                        props: {
                            label: 'Publish',
                            action: { method: 'action', writing: true },
                            successNotificationTitle: 'Published',
                        },
                    },
                ],
            },
        },
    )
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('textbox')).toHaveAttribute(
        'aria-invalid',
        'true',
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox').fill('Grace')
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(dialog.getByRole('alert')).toContainText('surrounding form')
    await expect(dialog.getByRole('textbox')).toHaveValue('Grace')
    await expect(page.getByText('Published', { exact: true })).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Review' }).click()
    const confirmation = page.getByRole('alertdialog')
    await confirmation.getByRole('button', { name: 'Proceed' }).click()
    await expect(
        page.getByRole('listitem').filter({ hasText: 'surrounding form' }),
    ).toBeVisible()
    await confirmation.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('textbox').fill('Team')
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(page.getByRole('textbox')).not.toHaveAttribute(
        'aria-invalid',
        'true',
    )
    await expect(
        page.getByText('Published', { exact: true }).first(),
    ).toBeVisible()
})

test('a lost response replaces earlier advice to retry the action', async (context) => {
    let attempts = 0
    const page = await renderRepeater(
        context,
        (route) =>
            ++attempts === 1 ? route.fulfill({ status: 422 }) : route.abort(),
        {
            component: {
                type: 'button',
                key: 'settings.place',
                props: {
                    label: 'Place order',
                    action: { method: 'action', writing: true },
                },
            },
        },
    )
    const trigger = page.getByRole('button', { name: 'Place order' })
    await trigger.click()
    await expect(page.getByText(/try again/i)).toBeVisible()
    await trigger.click()
    await expect(trigger).toBeDisabled()
    await expect(page.getByText(/couldn't confirm/)).toBeVisible()
    await expect(page.getByText(/try again/i)).toHaveCount(0)
})

for (const inForm of [true, false]) {
    test(`a custom action ${inForm ? 'inside' : 'outside'} a form distinguishes aborting before and after dispatch`, async (context) => {
        const sent = Promise.withResolvers()
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        let attempts = 0
        const page = await renderRepeater(
            context,
            async (route) => {
                attempts++
                sent.resolve()
                await release.promise
                return route.abort()
            },
            {
                inForm,
                component: {
                    type: 'custom-action',
                    key: inForm ? 'settings.place' : 'place',
                    props: {},
                },
            },
        )
        const submit = page.getByRole('button', { name: 'Place order' })
        const status = page.getByLabel('Order outcome')
        await submit.click()
        await sent.promise
        await page.getByRole('button', { name: 'Stop waiting' }).click()
        await expect(status).toHaveText('unknown')
        await submit.click()
        await expect(status).toHaveText('cancelled')
        assert.equal(attempts, 1)
    })
}

test('a custom layout cannot reenable an interrupted action or an uncertain page form by remounting them', async (context) => {
    const sent = Promise.withResolvers()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    let attempts = 0
    const page = await renderRepeater(
        context,
        async (route) => {
            attempts++
            if (route.request().postDataJSON().method === 'action') {
                sent.resolve()
                await release.promise
            }
            return route.abort()
        },
        {
            inForm: false,
            component: {
                type: 'conditional',
                props: {},
                schema: [
                    {
                        type: 'button',
                        key: 'send',
                        props: {
                            label: 'Send receipt',
                            action: { method: 'action', writing: true },
                        },
                    },
                    {
                        type: 'form',
                        key: 'order',
                        props: {
                            state: { name: 'Ada' },
                            submitActionLabel: 'Place order',
                        },
                        schema: [surfaceField('order')],
                    },
                ],
            },
        },
    )
    const submit = page.getByRole('button', { name: 'Place order' })
    const send = page.getByRole('button', { name: 'Send receipt' })
    const toggle = page.getByRole('button', { name: 'Toggle content' })
    await submit.click()
    await expect(page.getByRole('alert')).toContainText("couldn't confirm")
    await send.click()
    await sent.promise
    await toggle.click()
    await expect(send).toHaveCount(0)
    await toggle.click()
    await expect(send).toBeDisabled()
    await expect(submit).toBeDisabled()
    await expect(page.locator('form')).toContainText("couldn't confirm")
    await page.getByRole('textbox').press('Enter')
    release.resolve()
    assert.equal(attempts, 2)
})

test('hiding and restoring a trigger cannot repeat a dispatched action whose response was lost', async (context) => {
    const sent = Promise.withResolvers()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderRepeater(
        context,
        async (route) => {
            sent.resolve()
            await release.promise
            return route.fulfill({ json: { result: null } })
        },
        {
            state: { name: 'Ada' },
            component: [
                surfaceField('settings'),
                {
                    type: 'button',
                    key: 'settings.place',
                    hiddenWhen: { eq: [{ state: 'name' }, { value: '' }] },
                    props: {
                        label: 'Place order',
                        action: { method: 'action', writing: true },
                    },
                },
            ],
        },
    )
    const trigger = page.getByRole('button', { name: 'Place order' })
    await trigger.click()
    await sent.promise
    await page.getByRole('textbox').fill('')
    await expect(trigger).toHaveCount(0)
    await page.getByRole('textbox').fill('Ada')
    await expect(trigger).toBeDisabled()
    await expect(page.getByText(/couldn't confirm/).first()).toBeVisible()
    release.resolve()
})

test('a write can remove its own trigger, notify once and open a newly available dialog', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: 17,
                    replacement: { action: 'next.review' },
                    schema: [
                        {
                            type: 'section',
                            props: { heading: 'Drafts', collapsible: true },
                            schema: [
                                {
                                    type: 'unordered-list',
                                    props: {},
                                    schema: [
                                        {
                                            type: 'action-group',
                                            props: { label: 'Tools' },
                                            schema: [
                                                reviewAction(
                                                    'settings.tools.next.review',
                                                ),
                                            ],
                                        },
                                    ],
                                },
                            ],
                        },
                    ],
                },
            }),
        {
            state: { name: 'Draft' },
            component: {
                type: 'button',
                key: 'settings.tools.draft.publish',
                props: {
                    actionName: 'draft.publish',
                    label: 'Publish',
                    action: { method: 'action', writing: true },
                    successNotificationTitle: 'Draft published',
                    successRedirectUrl: '/unwanted',
                },
            },
        },
    )
    const publish = page.getByRole('button', { name: 'Publish' })
    await publish.click()
    await expect(page.getByRole('alertdialog')).toBeVisible()
    await expect(
        page.getByRole('listitem', {
            name: 'Draft published',
            includeHidden: true,
        }),
    ).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(publish).toHaveCount(0)
    await expect(
        page.getByRole('button', { name: /Tools|Drafts/ }),
    ).toHaveCount(0)
    await expect(page.locator('form').getByRole('list')).toHaveCount(0)
})

test('a confirmed URL follows its expression color, keeps Cancel neutral and only navigates on agreement', async (context) => {
    const visit = confirmedButton(
        'settings.visit',
        {
            label: 'Visit site',
            trigger: 'iconButton',
            icon: 'heroicon-arrow-top-right-on-square',
            url: '/site',
        },
        {
            props: {
                heading: 'Leave this page?',
                submitActionLabel: 'Continue',
                cancelActionLabel: 'Cancel',
            },
        },
    )
    visit.expressions = {
        color: { state: 'name' },
        requiresConfirmation: {
            not: { eq: [{ state: 'name' }, { value: 'primary' }] },
        },
    }
    const page = await renderRepeater(
        context,
        () => assert.fail('Unexpected POST'),
        {
            state: { name: 'primary' },
            component: {
                type: 'section',
                props: { heading: 'Destination' },
                schema: [surfaceField('settings'), visit],
            },
        },
    )
    await addTheme(page)
    await page.addStyleTag({
        content: ':root { --ocean: #123456; --plum: #631061; }',
    })
    await page.route('http://filament.test/site', (route) =>
        route.fulfill({ body: 'Destination' }),
    )
    const trigger = page.getByRole('button', { name: 'Visit site' })
    const confirm = page.getByRole('button', { name: 'Continue' })
    const cancel = page.getByRole('button', { name: 'Cancel' })
    await expect(
        page.getByRole('link', { name: 'Visit site' }),
    ).toHaveAttribute('href', '/site')
    await page.getByRole('textbox').fill('ocean')
    await expect(trigger).toHaveCSS('background-color', 'rgb(18, 52, 86)')
    await trigger.press('Enter')
    await expect(cancel).toBeFocused()
    await expect(confirm).toHaveCSS('background-color', 'rgb(18, 52, 86)')
    await expect(cancel).toHaveCSS('background-color', 'rgb(255, 255, 255)')
    await confirm.hover()
    await assertAccessible(page)
    await cancel.click()
    await expect(
        page.getByRole('alertdialog', { includeHidden: true }),
    ).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await expect(page).toHaveURL('http://filament.test/')
    await page.getByRole('textbox').fill('plum')
    await expect(trigger).toHaveCSS('background-color', 'rgb(99, 16, 97)')
    await trigger.click()
    await expect(confirm).toHaveCSS('background-color', 'rgb(99, 16, 97)')
    await confirm.click()
    await expect(page).toHaveURL('http://filament.test/site')
})

test('a dialog starts its own heading outline unless its schema sets a level', async (context) => {
    const edit = modalButton('edit')
    const review = modalButton('review', { label: 'Review' })
    for (const button of [edit, review]) {
        button.surfaces.modal.content = surfaceContent({}, [
            { type: 'section', props: { heading: 'Contact details' } },
        ])
    }
    review.surfaces.modal.content.schemaLayout = { rootHeadingLevel: 5 }
    const page = await renderRepeater(context, null, {
        inForm: false,
        component: {
            type: 'section',
            props: { heading: 'Membership', headingLevel: 'h3' },
            schema: [edit, review],
        },
    })
    for (const [name, level] of [
        ['Edit', 3],
        ['Review', 5],
    ]) {
        await page.getByRole('button', { name }).click()
        const dialog = page.getByRole('dialog', { name })
        await expect(
            dialog.getByRole('heading', { name, level: 2 }),
        ).toBeVisible()
        await expect(
            dialog.getByRole('heading', { name: 'Contact details', level }),
        ).toBeVisible()
        await dialog.getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog).toHaveCount(0)
    }
})

test('confirmation schemas support nested modals and confirmed custom footer buttons through the surface lifecycle', async (context) => {
    const requests = []
    const accept = confirmedButton(
        'footer.accept',
        { label: 'Archive project', color: 'berry', submit: true },
        {
            props: {
                heading: 'Archive now?',
                submitActionLabel: 'Archive now',
                cancelActionLabel: 'Keep reviewing',
            },
        },
    )
    const details = modalButton('details', { label: 'Review details' })
    details.surfaces.modal = {
        ...details.surfaces.modal,
        applyForm: null,
        defaultFooter: true,
        props: {
            heading: 'Archive details',
            cancelActionLabel: 'Back to confirmation',
        },
        content: {
            schema: [
                { type: 'text', props: { content: 'Files are retained.' } },
                defaultFooter({ submit: false }),
            ],
        },
    }
    const archive = confirmedButton(
        'archive',
        {
            label: 'Archive',
            color: 'warning',
            action: { method: 'action', writing: true },
        },
        {
            props: { heading: 'Archive project?', description: null },
            defaultFooter: false,
            content: {
                schema: [
                    {
                        type: 'text',
                        props: {
                            content: 'The project will become read-only.',
                        },
                    },
                    details,
                    {
                        type: 'slot',
                        props: { slot: 'footer' },
                        schema: [
                            {
                                type: 'button',
                                key: 'footer.cancel',
                                props: { label: 'Keep project', close: true },
                            },
                            accept,
                        ],
                    },
                ],
            },
        },
    )
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return requests.length === 1
                ? route.fulfill({
                      status: 403,
                      json: { message: 'Private server details' },
                  })
                : route.fulfill({ json: { result: false } })
        },
        { inForm: false, component: archive },
    )
    await addTheme(page)
    await page.addStyleTag({ content: ':root { --berry: #841541; }' })
    const trigger = page.getByRole('button', { name: 'Archive', exact: true })
    await trigger.click()
    const outer = page.getByRole('alertdialog', {
        name: 'Archive project?',
        exact: true,
    })
    await expect(outer).toContainText('The project will become read-only.')
    await expect(
        outer.getByRole('button', { name: 'Archive project' }),
    ).toHaveCSS('background-color', 'rgb(132, 21, 65)')
    await outer
        .getByRole('button', { name: 'Review details', exact: true })
        .click()
    const detailDialog = page.getByRole('dialog', {
        name: 'Archive details',
        exact: true,
    })
    await expect(detailDialog).toContainText('Files are retained.')
    await detailDialog
        .getByRole('button', { name: 'Back to confirmation', exact: true })
        .click()
    await expect(
        outer.getByRole('button', { name: 'Review details', exact: true }),
    ).toBeFocused()
    await outer
        .getByRole('button', { name: 'Archive project', exact: true })
        .click()
    const inner = page.getByRole('alertdialog', {
        name: 'Archive now?',
        exact: true,
    })
    await inner
        .getByRole('button', { name: 'Keep reviewing', exact: true })
        .click()
    await expect(inner).toHaveCount(0)
    assert.equal(requests.length, 0)
    await outer
        .getByRole('button', { name: 'Archive project', exact: true })
        .click()
    await inner
        .getByRole('button', { name: 'Archive now', exact: true })
        .click()
    await expect(
        page.getByRole('listitem').filter({ hasText: "aren't allowed" }),
    ).toBeVisible()
    await expect(page.locator('body')).not.toContainText(
        'Private server details',
    )
    await inner
        .getByRole('button', { name: 'Archive now', exact: true })
        .click()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(trigger).toBeFocused()
    assert.deepEqual(
        requests.map(({ component, method }) => [component, method]),
        [
            ['archive', 'action'],
            ['archive', 'action'],
        ],
    )
})

for (const name of ['', 'Ada']) {
    test(`opening a validating action from the URL checks the ${name ? 'valid' : 'invalid'} draft once`, async (context) => {
        const review = confirmedButton(
            'settings.review',
            {
                label: 'Review',
                openFromUrl: true,
                validateParentForm: true,
                action: { method: 'action', writing: true },
            },
            { props: { heading: 'Review name?' } },
        )
        const component = {
            type: 'section',
            props: { heading: 'Details' },
            schema: [surfaceField('settings'), review],
        }
        const requests = []
        const page = await renderRepeater(
            context,
            (route) => {
                requests.push(route.request().postDataJSON().method)
                return route.fulfill({
                    json: {
                        result: null,
                        schema: [component],
                        errors: name ? {} : { name: 'Enter a name.' },
                        ...(name ? {} : { outcome: 'halt' }),
                    },
                })
            },
            {
                state: { name },
                component,
                strict: true,
                // Classic's links name the action. Its full key also works.
                query: name ? '?action=review' : '?action=settings.review',
            },
        )
        if (name) {
            await expect(page.getByRole('alertdialog')).toBeVisible()
        } else {
            await expect(page.getByRole('textbox')).toBeFocused()
            await expect(page.getByRole('alertdialog')).toHaveCount(0)
        }
        assert.deepEqual(requests, ['validateParentForm'])
    })
}

test('grouped validation follows menu focus restoration and ignores a changed modal key', async (context) => {
    const review = confirmedButton(
        'settings.tools.review',
        {
            label: 'Review',
            validateParentForm: true,
            action: { method: 'action', writing: true },
        },
        { props: { heading: 'Review name?' } },
    )
    const component = {
        type: 'section',
        props: { heading: 'Details' },
        schema: [
            surfaceField('settings'),
            {
                type: 'action-group',
                key: 'settings.tools',
                props: { label: 'Tools' },
                schema: [
                    review,
                    {
                        type: 'button',
                        key: 'settings.tools.check',
                        props: {
                            label: 'Check',
                            action: { method: 'action', writing: true },
                        },
                    },
                ],
            },
        ],
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const { state } = route.request().postDataJSON()
            if (state.name) review.surfaces.modal.key = 'replacement'
            return route.fulfill({
                json: {
                    result: null,
                    schema: [component],
                    errors: state.name ? {} : { name: 'Enter a name.' },
                    ...(state.name ? {} : { outcome: 'halt' }),
                },
            })
        },
        { state: { name: '' }, component, strict: true },
    )
    await addTheme(page)
    const tools = page.getByRole('button', { name: 'Tools' })
    const item = page.getByRole('menuitem', { name: 'Review' })
    const field = page.getByRole('textbox')
    await tools.press('ArrowDown')
    await page.getByRole('menuitem', { name: 'Check' }).press('Enter')
    await expect(field).toHaveAttribute('aria-invalid', 'true')
    await expect(field).toBeFocused()
    await field.fill(' ')
    await field.fill('')
    await tools.press('ArrowDown')
    await item.press('Enter')
    await expect(field).toBeFocused()
    await field.fill('Ada')
    await tools.click()
    await item.click()
    await expect(field).not.toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await tools.click()
    await item.click()
    await expect(page.getByRole('alertdialog')).toBeVisible()
})

test('an earlier action cannot borrow a later menu command’s focus after a correction', async (context) => {
    const component = {
        type: 'section',
        props: { heading: 'Details' },
        schema: [
            surfaceField('settings'),
            {
                type: 'action-group',
                key: 'settings.tools',
                props: { label: 'Tools' },
                schema: ['Check', 'Preview'].map((label) => ({
                    type: 'button',
                    key: `settings.tools.${label.toLowerCase()}`,
                    props: {
                        label,
                        action: { method: 'action', writing: true },
                    },
                })),
            },
        ],
    }
    const first = Promise.withResolvers()
    const page = await renderRepeater(
        context,
        async (route) => {
            const { state } = route.request().postDataJSON()
            if (!state.name) await first.promise
            return route.fulfill({
                json: {
                    result: null,
                    schema: [component],
                    ...(state.name
                        ? { state: { name: 'Ada Lovelace' }, errors: {} }
                        : {
                              errors: { name: 'Enter a name.' },
                              outcome: 'halt',
                          }),
                },
            })
        },
        { state: { name: '' }, component },
    )
    await addTheme(page)
    const tools = page.getByRole('button', { name: 'Tools' })
    const field = page.getByRole('textbox')
    const started = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await tools.click()
    await page.getByRole('menuitem', { name: 'Check' }).press('Enter')
    await started
    await field.fill('Ada')
    await tools.click()
    await page.getByRole('menuitem', { name: 'Preview' }).press('Enter')
    await expect(tools).toBeFocused()
    first.resolve()
    await expect(field).toHaveValue('Ada Lovelace')
    await expect(tools).toBeFocused()
})

function editorWithFooter(...extras) {
    const editor = modalButton('settings.edit')
    const content = surfaceContent({ name: 'Ada' }, [surfaceField()])
    content.schema[1] = defaultFooter({ extras })
    Object.assign(editor.surfaces.modal, {
        defaultFooter: true,
        unsavedChangesAlert: true,
        content,
    })
    return editor
}

test('a footer confirmation validates the live draft, keeps newer edits and replaces itself with an independent sibling', async (context) => {
    const action = 'editor.modalFooter.check'
    const check = confirmedButton(
        action,
        {
            label: 'Check draft',
            action: { method: 'action', writing: true },
            validateParentForm: true,
        },
        {
            props: {
                heading: 'Check name?',
                submitActionLabel: 'Proceed',
                cancelActionLabel: 'Back',
            },
        },
    )
    check.expressions = {
        disabled: { eq: [{ state: 'name' }, { value: 'Locked' }] },
    }
    check.columnOrder = [
        {
            if: [
                check.expressions.disabled,
                { value: { default: -1 } },
                { value: { default: 2 } },
            ],
        },
    ]
    const editor = editorWithFooter(
        {
            type: 'footer-action',
            key: 'footer.check',
            props: { form: 'editor', action },
        },
        reviewAction('footer.review'),
    )
    const schema = editor.surfaces.modal.content.schema[0].schema
    schema.push({
        type: 'slot',
        key: 'editor.modalFooter',
        props: { slot: 'modalFooter' },
        schema: [check],
    })
    const calls = []
    const held = Promise.withResolvers()
    const page = await renderRepeater(
        context,
        async (route) => {
            const {
                arguments: { request },
            } = route.request().postDataJSON()
            calls.push(request)
            if (request.state.name === 'Slow') await held.promise
            const result =
                request.component === 'footer.review'
                    ? { result: null }
                    : request.method === 'action'
                      ? {
                            result: true,
                            schema,
                            state: { name: 'Reviewed' },
                            replacement: { action: 'review' },
                        }
                      : request.state.name
                        ? { result: null, schema, errors: {} }
                        : {
                              result: null,
                              schema,
                              errors: { name: 'Enter a name.' },
                              outcome: 'halt',
                          }
            await route.fulfill({ json: { result } })
        },
        { inForm: false, strict: true, component: editor },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    await addTheme(page)
    await button('Edit').click()
    const field = page.getByRole('textbox')
    const trigger = button('Check draft')
    const cell = page.locator('.fi-sc-item:has(> .fi-modal-footer-action)')
    await expect(cell).toHaveCSS('order', '2')
    await field.fill('Locked')
    await expect(trigger).toBeDisabled()
    await expect(cell).toHaveCSS('order', '-1')
    await field.fill('')
    await trigger.click()
    await expect(field).toBeFocused()
    await expect(field).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await field.fill('Slow')
    await trigger.click()
    await expect.poll(() => calls.length).toBe(2)
    await field.fill('Grace')
    held.resolve()
    await expect(trigger).toBeEnabled()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await trigger.click()
    await expect(button('Back')).toBeVisible()
    assert.equal(
        await page.evaluate(() => window.openAction('footer.check')),
        false,
    )
    await button('Back').click()
    await expect(trigger).toBeFocused()
    await expect(field).toHaveValue('Grace')
    await expect(field).not.toHaveAttribute('aria-invalid', 'true')
    await trigger.click()
    await button('Proceed').click()
    await button('Publish').click()
    await expect(field).toHaveValue('Reviewed')
    assert.deepEqual(
        calls.map(({ component, method, state }) => [
            component,
            method,
            state.name,
        ]),
        [
            [action, 'validateParentForm', ''],
            [action, 'validateParentForm', 'Slow'],
            [action, 'validateParentForm', 'Grace'],
            [action, 'validateParentForm', 'Grace'],
            [action, 'action', 'Grace'],
            ['footer.review', 'action', undefined],
        ],
    )
})

function reviewAction(key) {
    return confirmedButton(
        key,
        {
            label: 'Review',
            hiddenTrigger: true,
            arguments: { source: 'draft', record: 1 },
            action: { method: 'action', writing: true },
        },
        {
            props: {
                heading: 'Publish now?',
                submitActionLabel: 'Publish',
                cancelActionLabel: 'Not yet',
            },
        },
    )
}

for (const cancelParentActions of [false, true]) {
    test(`replacing a footer confirmation opens a triggerless sibling ${cancelParentActions ? 'of the cancelled parent' : 'inside the dirty editor'}`, async (context) => {
        const create = confirmedButton(
            'footer.create',
            {
                label: 'Create',
                action: { method: 'action', writing: true },
                ...(cancelParentActions && { cancelParentActions }),
            },
            {
                props: {
                    heading: 'Create post?',
                    submitActionLabel: 'Create post',
                    cancelActionLabel: 'Back',
                },
            },
        )
        const editor = editorWithFooter(create, reviewAction('footer.review'))
        const calls = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                const nested = request.method === 'surface'
                calls.push(nested ? request.arguments.request : request)
                const response =
                    calls.length === 1
                        ? {
                              result: 42,
                              replacement: {
                                  action: 'review',
                                  arguments: { record: 42 },
                              },
                          }
                        : { result: true }
                return route.fulfill({
                    json: nested ? { result: response } : response,
                })
            },
            {
                inForm: false,
                strict: true,
                component: {
                    type: 'section',
                    props: { heading: 'Drafts' },
                    schema: [editor, reviewAction('settings.review')],
                },
            },
        )
        const button = (name) => page.getByRole('button', { name, exact: true })
        await addTheme(page)
        await button('Edit').click()
        await page.getByRole('textbox').fill('Keep this draft')
        await expect(button('Review')).toHaveCount(0)
        await button('Create').click()
        await button('Create post').click()
        await expect(button('Not yet')).toBeFocused()
        await expect(
            page.getByRole('alertdialog', { includeHidden: true }),
        ).toHaveCount(1)
        assert.equal(calls.length, 1)
        if (!cancelParentActions) await assertAccessible(page)
        await button('Publish').click()
        await expect(
            button(cancelParentActions ? 'Edit' : 'Create'),
        ).toBeFocused()
        if (!cancelParentActions)
            await expect(page.getByRole('textbox')).toHaveValue(
                'Keep this draft',
            )
        assert.deepEqual(
            calls.map(({ component }) => component),
            [
                'footer.create',
                cancelParentActions ? 'settings.review' : 'footer.review',
            ],
        )
        assert.deepEqual(calls[1].arguments, { source: 'draft', record: 42 })
    })
}

test('a triggerless replacement keeps its background status outside the menu', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => {
            const { component, method } = route.request().postDataJSON()
            if (component === 'settings.start')
                return route.fulfill({
                    json: { result: null, replacement: { action: 'review' } },
                })
            if (method === 'actionResult')
                return route.fulfill({
                    json: { result: { id: 'publish-1', outcome: 'success' } },
                })
            return route.fulfill({
                json: {
                    result: null,
                    outcome: 'accepted',
                    requestId: 'publish-1',
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'action-group',
                props: { label: 'Drafts' },
                schema: [
                    {
                        type: 'button',
                        key: 'settings.start',
                        props: {
                            label: 'Start',
                            action: { method: 'action', writing: true },
                        },
                    },
                    reviewAction('settings.review'),
                ],
            },
        },
    )
    await page.getByRole('button', { name: 'Drafts' }).click()
    await page.getByRole('menuitem', { name: 'Start' }).click()
    await page.getByRole('button', { name: 'Publish' }).click()
    await page.getByRole('button', { name: 'Check status' }).click()
    await expect(
        page.getByRole('listitem', { name: 'Completed', includeHidden: true }),
    ).toBeVisible()
})

test('a direct replacement uses the current row and never runs an unavailable destination', async (context) => {
    const calls = []
    const members = repeater(['ada', 'grace'])
    members.props.itemIdentity = 'id'
    for (const row of members.schema)
        row.schema.push(reviewAction(`${row.key}.review`))
    const start = {
        type: 'button',
        key: 'settings.members.ada.start',
        props: { label: 'Start', action: { method: 'action', writing: true } },
    }
    members.schema[0].schema.push(start)
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            calls.push([request.component, request.arguments.identity])
            return route.fulfill({
                json: {
                    result: null,
                    replacement: {
                        action: calls.length === 1 ? 'review' : 'start',
                        arguments: request.arguments,
                    },
                },
            })
        },
        {
            component: members,
            state: {
                members: ['ada', 'grace'],
                'members.ada.id': { team: 7, id: 42 },
                'members.grace.id': 17,
                'members.ada.name': 'Ada',
                'members.grace.name': 'Grace',
            },
        },
    )
    const startButton = page.getByRole('button', { name: 'Start' })
    await startButton.click()
    await page.getByRole('button', { name: 'Publish' }).click()
    await expect(
        page.getByText('The next action is unavailable.').first(),
    ).toBeVisible()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(startButton).toBeFocused()
    assert.deepEqual(calls, [
        ['settings.members.ada.start', { team: 7, id: 42 }],
        ['settings.members.ada.review', { team: 7, id: 42 }],
    ])
})

test('a successful footer delete cancels the dirty editor without submitting it, but dismissal and failure preserve it', async (context) => {
    const requests = []
    const remove = confirmedButton(
        'footer.delete',
        {
            label: 'Delete',
            color: 'danger',
            action: { method: 'action', writing: true },
            cancelParentActions: true,
        },
        {
            props: {
                heading: 'Delete member?',
                submitActionLabel: 'Delete member',
                cancelActionLabel: 'Keep editing',
            },
        },
    )
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return requests.length === 1
                ? route.fulfill({ status: 403, json: {} })
                : route.fulfill({ json: { result: { result: false } } })
        },
        { inForm: false, component: editorWithFooter(remove) },
    )
    await addTheme(page)
    const button = (name) => page.getByRole('button', { name, exact: true })
    await button('Edit').click()
    await page.getByRole('textbox').fill('Unsaved name')
    await button('Delete').click()
    await expect(button('Keep editing')).toBeFocused()
    await assertAccessible(page)
    await button('Keep editing').click()
    await expect(
        page.getByRole('alertdialog', { includeHidden: true }),
    ).toHaveCount(0)
    await expect(button('Delete')).toBeFocused()
    await expect(page.getByRole('textbox')).toHaveValue('Unsaved name')
    assert.equal(requests.length, 0)
    await button('Delete').click()
    await button('Delete member').click()
    await expect(
        page.getByRole('listitem').filter({ hasText: "aren't allowed" }),
    ).toBeVisible()
    await expect(page.getByRole('alertdialog')).toBeVisible()
    await button('Delete member').click()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(button('Edit')).toBeFocused()
    assert.equal(requests.length, 2)
    for (const request of requests) {
        assert.equal(request.method, 'surface')
        assert.equal(request.arguments.request.component, 'footer.delete')
        assert.equal(request.arguments.request.method, 'action')
    }
})

test('a delayed direct response cannot replace a newer draft or open a disabled dialog', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const rename = modalButton('rename', { label: 'Rename' })
    rename.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    const blocked = reviewAction('blocked')
    blocked.props.disabled = true
    let calls = 0
    const page = await renderRepeater(
        context,
        async (route) => {
            await release.promise
            return route.fulfill({
                json: {
                    result: true,
                    replacement: {
                        action: ++calls === 1 ? 'review' : 'blocked',
                    },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'section',
                props: { heading: 'Actions' },
                schema: [
                    {
                        type: 'button',
                        key: 'check',
                        props: {
                            label: 'Check',
                            action: { method: 'action', writing: false },
                        },
                    },
                    rename,
                    reviewAction('review'),
                    blocked,
                ],
            },
        },
    )
    const check = page.getByRole('button', {
        name: 'Check',
        includeHidden: true,
    })
    await check.click()
    await expect(check).toBeDisabled()
    await page.getByRole('button', { name: 'Rename' }).click()
    const draft = page.getByRole('textbox')
    await draft.fill('Grace')
    release.resolve()
    await expect(check).toBeEnabled()
    await expect(draft).toHaveValue('Grace')
    await page.keyboard.press('Escape')
    await expect(draft).toHaveCount(0)
    await check.click()
    await expect(
        page.getByText('The next action is unavailable.').first(),
    ).toBeVisible()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    assert.equal(calls, 2)
})

test('a direct footer action cannot cancel a sibling draft opened after its request started', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const rename = modalButton('footer.rename', { label: 'Rename' })
    rename.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    const archive = {
        type: 'button',
        key: 'footer.archive',
        props: {
            label: 'Archive',
            action: { method: 'action', writing: true },
            cancelParentActions: true,
        },
    }
    const page = await renderRepeater(
        context,
        async (route) => {
            await release.promise
            return route.fulfill({ json: { result: { result: true } } })
        },
        { inForm: false, component: editorWithFooter(archive, rename) },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    await button('Edit').click()
    const pending = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await button('Archive').click()
    await pending
    await button('Rename').click()
    const dialog = page.getByRole('dialog', { name: 'Rename' })
    const draft = dialog.getByRole('textbox')
    await draft.fill('New draft')
    release.resolve()
    await expect(
        page.getByRole('button', { name: 'Archive', includeHidden: true }),
    ).toBeEnabled()
    await expect(draft).toHaveValue('New draft')
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(button('Rename')).toBeFocused()
    await button('Archive').click()
    await expect(button('Edit')).toBeFocused()
})

for (const kind of ['confirmation', 'primary editor', 'independent editor']) {
    test(`a pending ${kind} cannot cancel a newer sibling draft on success`, async (context) => {
        const confirmation = kind === 'confirmation'
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const rename = modalButton('footer.rename', { label: 'Rename' })
        rename.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
            surfaceField(),
        ])
        const archive = confirmation
            ? confirmedButton(
                  'footer.archive',
                  {
                      label: 'Archive',
                      action: { method: 'action', writing: true },
                  },
                  {
                      props: {
                          heading: 'Archive?',
                          submitActionLabel: 'Apply',
                      },
                  },
              )
            : modalButton('footer.archive', { label: 'Archive' })
        archive.props.cancelParentActions = true
        if (!confirmation) archive.surfaces.modal.content = surfaceContent()
        if (kind === 'independent editor')
            archive.surfaces.modal.applyForm = null
        let reject = false
        const page = await renderRepeater(
            context,
            async (route) => {
                await release.promise
                if (reject) {
                    return route.fulfill({
                        json: {
                            result: {
                                result: {
                                    result: null,
                                    formErrors: ['Not ready'],
                                },
                            },
                        },
                    })
                }
                return route.fulfill({
                    json: {
                        result: {
                            result: confirmation
                                ? true
                                : {
                                      result: true,
                                      submitted: { state: {}, schema: [] },
                                      completion: { close: true },
                                  },
                        },
                    },
                })
            },
            { inForm: false, component: editorWithFooter(archive, rename) },
        )
        const button = (name) => page.getByRole('button', { name, exact: true })
        await button('Edit').click()
        await button('Archive').click()
        const dialog = page.getByRole(confirmation ? 'alertdialog' : 'dialog', {
            name: /Archive/,
            includeHidden: true,
        })
        const pending = page.waitForRequest(
            (request) => request.method() === 'POST',
        )
        await dialog.getByRole('button', { name: 'Apply' }).click()
        await pending
        await page.evaluate(() => window.openAction('footer.rename'))
        const draft = page
            .getByRole('dialog', { name: 'Rename' })
            .getByRole('textbox')
        await draft.fill('New draft')
        release.resolve()
        await expect(dialog).toHaveCount(0)
        await expect(draft).toHaveValue('New draft')
        await page.keyboard.press('Escape')
        await expect(button('Archive')).toBeVisible()
        if (kind === 'independent editor') {
            await button('Archive').click()
            reject = true
            await dialog.getByRole('button', { name: 'Apply' }).click()
            await expect(dialog).toContainText('Not ready')
            reject = false
            await dialog.getByRole('button', { name: 'Apply' }).click()
            await expect(
                page.getByRole('dialog', { includeHidden: true }),
            ).toHaveCount(0)
            await expect(button('Edit')).toBeFocused()
        }
    })
}

test('a queued confirmation that removes itself respects the refreshed stay-open setting', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const archive = confirmedButton(
        'editor.archive',
        {
            label: 'Archive',
            action: { method: 'action', writing: true },
            cancelParentActions: true,
        },
        {
            props: { heading: 'Archive?', submitActionLabel: 'Proceed' },
        },
    )
    const field = surfaceField()
    field.props.live = { debounce: 0 }
    const editor = modalButton('edit')
    editor.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        field,
        archive,
    ])
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON().arguments.request
            if (request.method === 'afterStateUpdated') {
                await release.promise
                archive.surfaces.modal.closeAfterSubmit = false
                return route.fulfill({
                    json: {
                        result: { result: null, schema: [field, archive] },
                    },
                })
            }
            return route.fulfill({
                json: { result: { result: true, schema: [field] } },
            })
        },
        { inForm: false, component: editor },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    const draft = page.getByRole('textbox')
    const pending = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await draft.fill('New draft')
    await pending
    await page.getByRole('button', { name: 'Archive' }).click()
    const proceed = page.getByRole('button', { name: 'Proceed' })
    await proceed.click()
    await expect(proceed).toBeDisabled()
    release.resolve()
    await expect(
        page.getByRole('alertdialog', { includeHidden: true }),
    ).toHaveCount(0)
    await expect(draft).toHaveValue('New draft')
    await expect(page.getByRole('button', { name: 'Archive' })).toHaveCount(0)
})

test('an editor waiting to close after a footer action refuses new drafts until its live update settles', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const archive = {
        type: 'button',
        key: 'footer.archive',
        props: {
            label: 'Archive',
            action: { method: 'action', writing: true },
            cancelParentActions: true,
        },
    }
    const editor = editorWithFooter(archive)
    const body = editor.surfaces.modal.content.schema[0].schema
    body[0].props.live = { debounce: 0 }
    const rename = modalButton('editor.rename', { label: 'Rename' })
    rename.surfaces.modal.content = surfaceContent()
    body.push(rename)
    const page = await renderRepeater(
        context,
        async (route) => {
            if (
                route.request().postDataJSON().arguments.request.method ===
                'afterStateUpdated'
            )
                await release.promise
            return route.fulfill({ json: { result: { result: true } } })
        },
        { inForm: false, component: editor },
    )
    const edit = page.getByRole('button', { name: 'Edit', exact: true })
    await edit.click()
    const pending = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('textbox').fill('Grace')
    await pending
    await page.getByRole('button', { name: 'Archive' }).click()
    await expect(page.getByRole('textbox')).toBeDisabled()
    const accepted = await page.evaluate(() =>
        window.openAction('editor.rename'),
    )
    assert.equal(accepted, false)
    release.resolve()
    await expect(edit).toBeFocused()
})

test('dismissal cancels through the nearest named action only, and an unknown success target cancels nothing', async (context) => {
    const child = confirmedButton(
        'footer.finish',
        {
            label: 'Finish',
            action: { method: 'action', writing: true },
            cancelParentActions: 'absent',
            cancelParentActionsOnClose: 'edit',
        },
        {
            props: {
                heading: 'Finish editing?',
                submitActionLabel: 'Finish now',
                cancelActionLabel: 'Back',
            },
        },
    )
    const outer = modalButton('review', { label: 'Review' })
    outer.surfaces.modal.applyForm = null
    outer.surfaces.modal.content = {
        schema: [editorWithFooter(child), defaultFooter({ submit: false })],
    }
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({ json: { result: { result: { result: true } } } }),
        { inForm: false, component: outer },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    await button('Review').click()
    await button('Edit').click()
    await page.getByRole('textbox').fill('Draft')
    await button('Finish').click()
    await button('Finish now').click()
    await expect(
        page.getByRole('alertdialog', { includeHidden: true }),
    ).toHaveCount(0)
    await expect(button('Finish')).toBeFocused()
    await expect(page.getByRole('textbox')).toHaveValue('Draft')
    await button('Finish').click()
    await expect(button('Back')).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(button('Edit')).toBeFocused()
    await expect(page.getByRole('dialog')).toHaveCount(1)
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
})

for (const operation of ['submit', 'close']) {
    test(`a nested confirmation preserves the opening button's ${operation} target`, async (context) => {
        const requests = []
        const editor = modalButton('edit')
        editor.surfaces.modal.defaultFooter = true
        editor.surfaces.modal.unsavedChangesAlert = operation === 'close'
        editor.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
            surfaceField(),
            confirmedButton(
                'editor.finish',
                {
                    label: 'Finish editing',
                    [operation]: operation === 'submit' ? 'editor' : true,
                },
                {
                    props: {
                        heading: 'Finish editing?',
                        submitActionLabel: 'Finish',
                        cancelActionLabel: 'Keep editing',
                    },
                },
            ),
        ])
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            submitted: {
                                state: request.arguments.request.state,
                                schema: [surfaceField()],
                            },
                            completion: { close: true },
                        },
                    },
                })
            },
            { inForm: false, component: editor },
        )
        const trigger = page.getByRole('button', { name: 'Edit', exact: true })
        await trigger.click()
        if (operation === 'close')
            await page
                .getByRole('dialog')
                .getByRole('textbox')
                .fill('Unsaved name')
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Finish editing', exact: true })
            .click()
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Finish', exact: true })
            .click()
        if (operation === 'close') {
            const discard = page.getByRole('alertdialog', {
                name: 'Discard changes?',
                exact: true,
            })
            await discard
                .getByRole('button', { name: 'Keep editing', exact: true })
                .click()
            await expect(page.getByRole('alertdialog')).toHaveCount(0)
            await expect(
                page.getByRole('dialog').getByRole('textbox'),
            ).toHaveValue('Unsaved name')
            await page
                .getByRole('dialog')
                .getByRole('button', { name: 'Finish editing', exact: true })
                .click()
            await page
                .getByRole('alertdialog', {
                    name: 'Finish editing?',
                    exact: true,
                })
                .getByRole('button', { name: 'Finish', exact: true })
                .click()
            await discard
                .getByRole('button', { name: 'Discard changes', exact: true })
                .click()
        }
        await expect(page.getByRole('alertdialog')).toHaveCount(0)
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await expect(trigger).toBeFocused()
        assert.equal(requests.length, operation === 'submit' ? 1 : 0)
        if (operation === 'submit') {
            assert.equal(requests[0].method, 'applySurface')
            assert.equal(requests[0].arguments.request.component, 'editor')
            assert.equal(requests[0].arguments.request.method, 'submit')
            assert.deepEqual(requests[0].arguments.request.state, {
                name: 'Ada',
            })
        }
    })
}

for (const operation of ['submit', 'close']) {
    test(`a busy parent refuses a nested confirmed ${operation} without reporting success`, async (context) => {
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const requests = []
        const field = surfaceField()
        field.props.live = { debounce: 0 }
        const finish = confirmedButton(
            'footer.finish',
            { label: 'Finish', [operation]: true },
            {
                props: {
                    heading: 'Finish now?',
                    submitActionLabel: 'Finish now',
                    cancelActionLabel: 'Keep editing',
                },
            },
        )
        const owner = confirmedButton(
            'archive',
            { label: 'Archive', action: { method: 'action', writing: true } },
            {
                props: { heading: 'Archive project?' },
                defaultFooter: false,
                content: surfaceContent({ name: 'Ada' }, [field]),
            },
        )
        owner.surfaces.modal.content.schema[1].schema = [finish]
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'surface') {
                    await release.promise
                    return route.fulfill({
                        json: {
                            result: {
                                result: null,
                                state: { name: 'Settled name' },
                            },
                        },
                    })
                }
                return route.fulfill({ json: { result: null } })
            },
            { inForm: false, component: owner },
        )
        const trigger = page.getByRole('button', {
            name: 'Archive',
            exact: true,
        })
        await trigger.click()
        const parent = page.getByRole('alertdialog', {
            name: 'Archive project?',
            exact: true,
        })
        await parent.getByRole('textbox').fill('Edited name')
        await expect.poll(() => requests.length).toBe(1)
        await parent
            .getByRole('button', { name: 'Finish', exact: true })
            .click()
        const child = page.getByRole('alertdialog', {
            name: 'Finish now?',
            exact: true,
        })
        await child
            .getByRole('button', { name: 'Finish now', exact: true })
            .click()
        await expect(
            page.getByRole('listitem', {
                name: 'Wait for the current change to finish.',
            }),
        ).toBeVisible()
        assert.equal(requests.length, 1)
        release.resolve()
        await expect(
            parent.getByRole('textbox', { includeHidden: true }),
        ).toHaveValue('Settled name')
        await child
            .getByRole('button', { name: 'Finish now', exact: true })
            .click()
        await expect(page.getByRole('alertdialog')).toHaveCount(0)
        await expect(trigger).toBeFocused()
        assert.deepEqual(
            requests.map((request) => request.method),
            operation === 'submit' ? ['surface', 'action'] : ['surface'],
        )
    })
}

test('an icon group trigger names its menu, and a group without a dropdown is a divided section of it', async (context) => {
    const action = (key, label, props = {}) => ({
        type: 'button',
        key,
        props: { label, url: `/${key}`, trigger: 'dropdownItem', ...props },
    })
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: {} }),
        {
            inForm: false,
            component: {
                type: 'action-group',
                key: 'more',
                props: {
                    label: 'More actions',
                    trigger: 'iconButton',
                    dropdownWidth: 'xs',
                },
                schema: [
                    action('more.edit', 'Edit', {
                        tooltip: 'Edit this post',
                        badge: '2',
                    }),
                    {
                        type: 'action-group',
                        key: 'more.share',
                        props: { label: 'Share', dropdown: false },
                        schema: [action('more.share.copy', 'Copy link')],
                    },
                    {
                        type: 'action-group',
                        key: 'more.export',
                        props: { label: 'Export', tooltip: 'Download a copy' },
                        schema: [action('more.export.csv', 'CSV')],
                    },
                ],
            },
        },
    )
    await addTheme(page)
    const trigger = page.getByRole('button', { name: 'More actions' })
    await expect(trigger).toHaveClass(/fi-btn-icon-only/)
    await trigger.click()
    const menu = page.getByRole('menu')
    await expect(menu).toHaveClass(/fi-width-xs/)
    await expect(
        menu
            .getByRole('group', { name: 'Share' })
            .getByRole('menuitem', { name: 'Copy link' }),
    ).toBeVisible()
    await expect(
        menu.getByRole('menuitem', { includeHidden: false }),
    ).toHaveCount(3)
    const edit = menu.getByRole('menuitem', { name: 'Edit' })
    await expect(edit.locator('.fi-badge')).toHaveText('2')
    await edit.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Edit this post')
    await menu.getByRole('menuitem', { name: 'Export' }).hover()
    await expect(page.getByRole('tooltip')).toHaveText('Download a copy')
    await assertAccessible(page)
})

test('an action drawn as a badge keeps its label, icon and operation', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: {} }),
        {
            inForm: false,
            component: {
                type: 'button',
                key: 'status',
                props: {
                    label: 'Draft',
                    trigger: 'badge',
                    color: 'warning',
                    tooltip: 'Change status',
                    url: '/status',
                },
            },
        },
    )
    await addTheme(page)
    const badge = page.getByRole('link', { name: 'Draft' })
    await expect(badge).toHaveClass(/fi-btn-badge/)
    await expect(badge).toHaveAttribute('href', '/status')
    await badge.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Change status')
    await assertAccessible(page)
})

test('popup actions keep the popup open while they run and after they fail', async (context) => {
    const { build } = await import('esbuild')
    const { chromium } = await import('playwright')
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    const bundle = await build({
        stdin: {
            resolveDir: 'ui',
            loader: 'tsx',
            contents: `
                import { createRoot } from 'react-dom/client'
                import { Notifications, sendNotification } from './react/index'
                createRoot(document.getElementById('root')).render(<Notifications duration={1500} />)
                window.tracked = []
                window.addEventListener('trackOrder', (event) => window.tracked.push(event.detail))
                window.ship = () => sendNotification({
                    title: 'Order shipped',
                    actions: [
                        { name: 'track', label: 'Track', trigger: 'link', size: 'sm', dispatch: { event: 'trackOrder', data: { order: 5 } } },
                        { name: 'unship', label: 'Unship', trigger: 'link', size: 'sm', page: { url: '/dashboard', action: 'unship' }, close: true },
                        { name: 'refund', label: 'Refund', trigger: 'link', size: 'sm', page: { url: '/dashboard', action: 'refund' }, close: true },
                        { name: 'elsewhere', label: 'Elsewhere', trigger: 'link', size: 'sm', page: { url: 'https://evil.test/dashboard', action: 'unship' }, close: true },
                    ],
                })
            `,
        },
        bundle: true,
        write: false,
        jsx: 'automatic',
    })
    const calls = []
    const refunding = Promise.withResolvers()
    await page.route('http://filament.test/dashboard', async (route) => {
        if (route.request().method() === 'GET')
            return route.fulfill({
                contentType: 'text/html',
                body: '<!doctype html><html lang="en"><title>Dashboard</title><main id="root"></main></html>',
            })
        const request = route.request().postDataJSON()
        assert.equal(request.method, 'filament:notificationAction')
        calls.push(request.component)
        if (request.component === 'refund') await refunding.promise
        return route.fulfill({
            json:
                request.component === 'refund'
                    ? {
                          result: null,
                          outcome: 'failure',
                          message: 'Refunds are closed for this order.',
                      }
                    : {
                          result: null,
                          feedback: {
                              successNotificationTitle: 'Order unshipped',
                          },
                      },
        })
    })
    await page.route('https://evil.test/**', (route) => {
        calls.push('evil')
        return route.abort()
    })
    await page.goto('http://filament.test/dashboard')
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    const popup = page.getByRole('listitem', { name: 'Order shipped' })
    const away = async () => {
        await page.mouse.move(5, 700)
        await page.evaluate(() => document.activeElement?.blur())
    }

    // A failed action, even a slow one, keeps the popup past its duration.
    await page.evaluate(() => window.ship())
    await popup.getByRole('button', { name: 'Refund' }).click()
    await away()
    await page.waitForTimeout(2000)
    await expect(popup).toBeVisible()
    refunding.resolve()
    await expect(
        page.getByRole('listitem', {
            name: 'Refunds are closed for this order.',
        }),
    ).toBeVisible()
    await page.waitForTimeout(2000)
    await expect(popup).toBeVisible()

    // A cross-origin page is refused before anything changes.
    await popup.getByRole('button', { name: 'Elsewhere' }).click()
    await expect(
        page.getByRole('listitem', {
            name: 'POST navigation requires a same-origin URL.',
        }),
    ).toBeVisible()
    await expect(popup).toBeVisible()

    // A successful action without `close` lets the popup time out again.
    await popup.getByRole('button', { name: 'Track' }).click()
    assert.deepEqual(await page.evaluate(() => window.tracked), [{ order: 5 }])
    await away()
    await expect(popup).toHaveCount(0, { timeout: 5000 })

    // A successful action with `close` closes it at once and shows the feedback.
    await page.evaluate(() => window.ship())
    await popup.getByRole('button', { name: 'Unship' }).click()
    await expect(popup).toHaveCount(0)
    await expect(
        page.getByRole('listitem', { name: 'Order unshipped' }),
    ).toBeVisible()
    assert.deepEqual(calls, ['refund', 'unship'])
})
