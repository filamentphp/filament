import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    defaultFooter,
    modalButton,
    renderRepeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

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
    const errors = page.getByRole('alert').filter({ hasText: /\S/ })
    await button.click()
    await expect(errors).toContainText("aren't allowed")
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
    await expect(errors).toHaveCount(0)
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
                            presentation: 'link',
                            url: '/docs',
                        },
                    },
                    {
                        type: 'button',
                        props: {
                            label: 'Open documentation',
                            presentation: 'icon',
                            icon: 'external-link',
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
    await expect(dialog.getByRole('alert')).toContainText("aren't allowed")
    await expect(dialog).not.toContainText('Internal secret')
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

test('a shortcut opens a confirmation and only success dispatches its result', async (context) => {
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            calls.push(route.request().postDataJSON().arguments)
            return route.fulfill({
                json: {
                    result: 42,
                    outcome: ['halt', 'cancel'][calls.length - 1],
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
                    dispatch: 'published',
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
    await page.evaluate(() => {
        window.results = []
        window.addEventListener('published', (event) =>
            window.results.push(event.detail),
        )
    })
    const trigger = page.getByRole('button', { name: 'Publish' })
    const proceed = page.getByRole('button', { name: 'Proceed' })
    await trigger.press('Control+Shift+p')
    await proceed.click()
    await expect(proceed).toBeEnabled()
    await proceed.click()
    await expect(proceed).toBeHidden()
    assert.deepEqual(await page.evaluate(() => window.results), [])
    await page.evaluate(() =>
        window.dispatchEvent(
            new CustomEvent('filament:open-action', {
                cancelable: true,
                detail: { key: 'publish', mount: { record: 8 } },
            }),
        ),
    )
    await proceed.click()
    await expect(proceed).toBeHidden()
    assert.deepEqual(calls, [{ record: 7 }, { record: 7 }, { record: 8 }])
    assert.deepEqual(await page.evaluate(() => window.results), [42])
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
            createAnother: ['role'],
        },
    })
    action.surfaces.modal.content = content
    action.props.arguments = { source: 'directory' }
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { mount, request } = route.request().postDataJSON().arguments
            calls.push({ mount, state: request.state })
            return route.fulfill({
                json: {
                    result: {
                        result: null,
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
    await page.getByRole('button', { name: 'Repeat', exact: true }).click()
    await expect(name).toHaveValue('')
    await expect(page.getByLabel('Role')).toHaveValue('Editor')
    await name.fill('Grace')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(name).toBeHidden()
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

test('a repeat submission that removes its trigger publishes its result without redirecting', async (context) => {
    const editor = modalButton('settings.invite')
    editor.props.successRedirectUrl = '#finished'
    editor.props.dispatch = 'invited'
    const content = surfaceContent({ name: 'Ada' }, [surfaceField()])
    content.schema[1].schema[0].props.createAnother = []
    editor.surfaces.modal.content = content
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    schema: [surfaceField('settings')],
                    result: {
                        result: 42,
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
    await page.evaluate(() => {
        window.results = []
        window.addEventListener('invited', (event) =>
            window.results.push(event.detail),
        )
    })
    const trigger = page.locator('[data-fi-action="settings.invite"]')
    await trigger.click()
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Apply' })
        .click()
    await expect(trigger).toHaveCount(0)
    assert.deepEqual(await page.evaluate(() => window.results), [42])
    assert.equal(new URL(page.url()).hash, '')
})

test('Enter follows a customized primary submitter without bypassing confirmation', async (context) => {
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
    editor.surfaces.modal.defaultFooter = true
    editor.surfaces.modal.content = content
    const calls = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { mount, request } = route.request().postDataJSON().arguments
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
    await expect(confirmation.getByRole('alert')).toContainText(
        'surrounding form',
    )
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

test('a write can remove its own trigger and still dispatch the accepted result once', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: { result: 17, schema: [surfaceField('settings')] },
            }),
        {
            state: { name: 'Draft' },
            component: {
                type: 'button',
                key: 'settings.publish',
                props: {
                    label: 'Publish',
                    action: { method: 'action', writing: true },
                    dispatch: 'published',
                },
            },
        },
    )
    await page.evaluate(() => {
        window.results = []
        window.addEventListener('published', (event) =>
            window.results.push(event.detail),
        )
    })
    const publish = page.getByRole('button', { name: 'Publish' })
    await publish.click()
    await expect(publish).toHaveCount(0)
    assert.deepEqual(await page.evaluate(() => window.results), [17])
})

test('a confirmed URL follows its expression color, keeps Cancel neutral and only navigates on agreement', async (context) => {
    const visit = confirmedButton(
        'settings.visit',
        {
            label: 'Visit site',
            presentation: 'icon',
            icon: 'external-link',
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
    await expect(inner.getByRole('alert')).toContainText("aren't allowed")
    await expect(inner).not.toContainText('Private server details')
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
        page.getByRole('alertdialog').getByRole('alert'),
    ).toContainText("aren't allowed")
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
        await expect(child.getByRole('alert')).toContainText(
            'Wait for the current change to finish.',
        )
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
