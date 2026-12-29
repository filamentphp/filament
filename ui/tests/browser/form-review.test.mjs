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

function deliverySection() {
    const save = {
        type: 'button',
        key: 'settings.delivery.footer.save',
        props: {
            label: 'Save delivery',
            action: {
                method: 'action',
                writing: true,
                savesFormComponent: true,
            },
        },
    }
    return {
        type: 'section',
        key: 'settings.delivery',
        props: { heading: 'Delivery' },
        schema: [
            {
                type: 'text-input',
                key: 'settings.delivery.city',
                props: { name: 'city', label: 'City', type: 'text' },
            },
            {
                type: 'slot',
                key: 'settings.delivery.footer',
                props: { slot: 'footer' },
                schema: [save],
            },
        ],
    }
}

test('saving a section keeps unrelated errors and edits made during the request', async (context) => {
    const finish = Promise.withResolvers()
    let rejected = false
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'submit')
                return route.fulfill({
                    json: {
                        result: null,
                        errors: { city: 'Unknown city.', note: 'Check note.' },
                        formErrors: ['Review the order.'],
                    },
                })
            if (!rejected) {
                rejected = true
                return route.fulfill({
                    json: {
                        result: null,
                        errors: { city: 'Delivery paused.' },
                        formErrors: ['Try delivery again.'],
                    },
                })
            }
            await finish.promise
            return route.fulfill({
                json: {
                    result: null,
                    validatedPaths: ['city'],
                    savedPaths: ['city'],
                    state: { city: 'PARIS' },
                },
            })
        },
        {
            state: { city: 'Paris', note: 'Draft', reference: '' },
            component: [
                deliverySection(),
                {
                    type: 'text-input',
                    key: 'settings.note',
                    props: { name: 'note', label: 'Note', type: 'text' },
                },
                {
                    type: 'text-input',
                    key: 'settings.reference',
                    props: {
                        name: 'reference',
                        label: 'Reference',
                        type: 'text',
                    },
                },
            ],
        },
    )
    const city = page.getByRole('textbox', { name: 'City' })
    const note = page.getByRole('textbox', { name: 'Note' })
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(city).toHaveAttribute('aria-invalid', 'true')
    const save = page.getByRole('button', { name: 'Save delivery' })
    await save.click()
    await expect(city).toHaveAccessibleDescription('Delivery paused.')
    await expect(note).toHaveAccessibleDescription('Check note.')
    await expect(page.getByText('Try delivery again.')).toBeVisible()
    await expect(page.getByText('Review the order.')).toBeVisible()
    const started = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await save.click()
    assert.equal(
        (await started).postDataJSON().component,
        'settings.delivery.footer.save',
    )
    const reference = page.getByLabel('Reference')
    await reference.fill('New reference')
    finish.resolve()
    await expect(city).toHaveValue('PARIS')
    await expect(city).not.toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByText('Try delivery again.')).toHaveCount(0)
    await expect(page.getByText('Review the order.')).toBeVisible()
    await expect(note).toHaveAttribute('aria-invalid', 'true')
    await expect(note).toHaveValue('Draft')
    await expect(reference).toHaveValue('New reference')
})

test('a section saved without a reload warns before another save', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({ json: { result: null, savedWithoutReload: true } }),
        { state: { city: 'Paris' }, component: deliverySection() },
    )
    await page.getByRole('button', { name: 'Save delivery' }).click()
    await expect(page.getByRole('alert')).toContainText(/saved.*reload/i)
    await expect(
        page.getByRole('button', { name: 'Save', exact: true }),
    ).toBeDisabled()
})

test('reviewing a section conflict retries that action rather than submitting the form', async (context) => {
    const requests = []
    const field = {
        path: 'city',
        token: 'comparison',
        draft: 'Nice',
        saved: 'Lyon',
    }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json:
                    requests.length === 1
                        ? { result: null, conflict: { fields: [field] } }
                        : {
                              result: null,
                              savedPaths: ['city'],
                              validatedPaths: ['city'],
                              editBaseline: 'next',
                              state: { city: 'Lyon' },
                          },
            })
        },
        {
            inForm: false,
            direction: 'rtl',
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { city: 'Paris' },
                    submitActionLabel: 'Save all',
                    editBaseline: 'first',
                },
                schema: [deliverySection()],
            },
        },
    )
    await page.getByRole('textbox').fill('Nice')
    await page.getByRole('button', { name: 'Save delivery' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('radio', { name: /Lyon/ }).click()
    await dialog.getByRole('button', { name: 'Save delivery' }).click()
    await expect(page.getByRole('textbox')).toHaveValue('Lyon')
    assert.deepEqual(
        requests.map(({ component }) => component),
        ['settings.delivery.footer.save', 'settings.delivery.footer.save'],
    )
    assert.deepEqual(requests[1].resolutions, {
        city: { token: 'comparison', choice: 'saved' },
    })
    await expect(
        page.getByRole('button', { name: 'Review changes' }),
    ).toHaveCount(0)
})

test('forms distinguish CSRF token mismatches from permission denials', async (context) => {
    let csrf = true
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                status: 403,
                headers: csrf ? { 'X-CSRF-Error': 'token-mismatch' } : {},
                json: {},
            }),
        { state: { name: 'Draft' }, component: surfaceField('settings') },
    )
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByRole('alert')).toHaveText(
        'This page has expired. Reload it to continue.',
    )
    await expect(page.getByRole('textbox')).toHaveValue('Draft')

    csrf = false
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(page.getByRole('alert')).toHaveText(
        "You aren't allowed to make these changes.",
    )
})

test('review distinguishes repeated fields, withholds private values and keeps only choices for unchanged comparisons', async (context) => {
    const requests = []
    const state = {
        name: 'Before',
        members: ['first', 'second'],
        'members.first.name': 'First',
        'members.second.name': 'Second',
        passcode: 'private original',
    }
    const schema = [
        surfaceField('settings'),
        repeater(state.members, {
            itemLabel: (item) => (item === 'first' ? 'Author' : 'Reviewer'),
        }),
        {
            type: 'text-input',
            key: 'settings.passcode',
            props: { name: 'passcode', label: 'Passcode', type: 'password' },
        },
    ]
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const first = requests.length === 1
            const conflict = {
                fields: [
                    {
                        path: 'members.second.name',
                        token: first ? 'one' : 'two',
                        saved: first ? 'External' : 'Changed',
                        draft: 'My edit',
                    },
                    ...(first
                        ? [{ path: 'passcode', token: 'private-token' }]
                        : []),
                ],
            }
            const submitted = {
                schema,
                state: { ...request.state, 'members.second.name': 'Changed' },
                editBaseline: 'next',
            }
            return route.fulfill({
                json: {
                    result: null,
                    ...(requests.length < 3 ? { conflict } : { submitted }),
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state,
                    submitActionLabel: 'Save',
                    editBaseline: 'start',
                },
                schema,
            },
        },
    )
    await addTheme(page)
    const save = page
        .locator('form')
        .getByRole('button', { name: 'Save', exact: true })
    const member = page.getByRole('textbox', { name: 'Member name' }).last()
    const passcode = page.locator('form').getByLabel('Passcode')
    await member.fill('My edit')
    await page.getByRole('textbox').first().fill('Unrelated edit')
    await passcode.fill('private edit')
    await save.click()
    const review = page.getByRole('dialog', { name: /record changed/ })
    const retry = review.getByRole('button', { name: 'Save', exact: true })
    await expect(review).toBeFocused()
    await expect(review).toHaveAccessibleDescription(/Nothing was saved/)
    const progress = review.getByRole('status')
    await expect(progress).toHaveText('2 to review')
    await expect(review).not.toContainText(/private|members\.second/i)
    await expect(retry).toBeDisabled()
    const group = review.getByRole('radiogroup', {
        name: 'Members › Reviewer › Member name',
    })
    await expect(group).toHaveAttribute('data-application-radio')
    await expect(group).toHaveAccessibleDescription('Originally: Second')
    const privateDraft = review
        .getByRole('radiogroup', { name: 'Passcode' })
        .getByRole('radio', { name: 'Your draft' })
    await privateDraft.press('Space')
    await expect(progress).toHaveText('1 to review')
    await page.keyboard.press('Escape')
    const reopen = page.getByRole('button', { name: 'Review changes' })
    await expect(reopen).toBeFocused()
    await expect(member).toHaveValue('My edit')
    await expect(passcode).toHaveValue('private edit')
    await expect(save).toBeDisabled()
    await reopen.click()
    await expect(privateDraft).toBeChecked()
    await group.getByRole('radio', { name: /My edit/ }).click()
    await expect(progress).toHaveText('Ready to save')
    await assertAccessible(page)
    await retry.click()
    await expect(review).toContainText('changed again')
    await expect(progress).toHaveText('1 to review')
    await expect(privateDraft).toBeChecked()
    await expect(
        group.getByRole('radio', { name: /My edit/ }),
    ).not.toBeChecked()
    await expect(retry).toBeDisabled()
    await group.getByRole('radio', { name: /Saved version.*Changed/ }).click()
    await retry.click()
    await expect(review).toHaveCount(0)
    await expect(member).toHaveValue('Changed')
    await expect(page.getByRole('textbox').first()).toHaveValue(
        'Unrelated edit',
    )
    assert.deepEqual(
        requests.map(({ editBaseline }) => editBaseline),
        ['start', 'start', 'start'],
    )
    assert.equal('resolutions' in requests[0], false)
    assert.deepEqual(requests[1].state, requests[0].state)
    assert.deepEqual(requests[2].state, requests[0].state)
    assert.deepEqual(requests[1].resolutions, {
        'members.second.name': { token: 'one', choice: 'draft' },
        passcode: { token: 'private-token', choice: 'draft' },
    })
    assert.deepEqual(requests[2].resolutions, {
        'members.second.name': { token: 'two', choice: 'saved' },
        passcode: { token: 'private-token', choice: 'draft' },
    })
    await save.click()
    await expect.poll(() => requests.length).toBe(4)
    assert.equal(requests[3].editBaseline, 'next')
    assert.equal('resolutions' in requests[3], false)
})

test('a late conflict announces the review without taking focus from another editor', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderRepeater(
        context,
        async (route) => {
            await release.promise
            return route.fulfill({
                json: {
                    result: null,
                    conflict: { fields: [{ path: 'name', token: 'changed' }] },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'tasks',
                props: {},
                schema: ['first', 'second'].map((key) => ({
                    type: 'form',
                    key,
                    props: {
                        state: { name: key },
                        submitActionLabel: 'Save',
                        editBaseline: 'opening',
                    },
                    schema: [surfaceField(key)],
                })),
            },
        },
    )
    await page.getByRole('button', { name: 'Save' }).first().click()
    const other = page.getByRole('textbox').last()
    await other.fill('Editing another record')
    release.resolve()
    const review = page.getByRole('button', { name: 'Review changes' })
    await expect(review).toBeVisible()
    await expect(
        page.getByRole('status').filter({ hasText: 'Nothing was saved' }),
    ).toBeVisible()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(other).toBeFocused()
    await review.click()
    await expect(page.getByRole('dialog')).toBeFocused()
})

test('a conflict with `closeAfterSubmit(false)` requires exactly one more confirmation', async (context) => {
    const requests = []
    const schema = [
        surfaceField('settings'),
        confirmedButton(
            'settings.publish',
            { label: 'Publish', submit: true },
            {
                closeAfterSubmit: false,
                props: { heading: 'Publish?', submitActionLabel: 'Proceed' },
            },
        ),
    ]
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json:
                    requests.length === 1
                        ? {
                              result: null,
                              conflict: {
                                  fields: [{ path: 'name', token: 'changed' }],
                              },
                          }
                        : {
                              result: null,
                              submitted: {
                                  state: request.state,
                                  schema,
                                  editBaseline: 'next',
                              },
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
                    editBaseline: 'opening',
                },
                schema,
            },
        },
    )
    await page.getByRole('button', { name: 'Publish' }).click()
    const proceed = page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Proceed' })
    await proceed.click()
    const review = page.getByRole('dialog', { name: /record changed/ })
    await review.getByRole('radio', { name: 'Your draft' }).click()
    await review.getByRole('button', { name: 'Publish' }).click()
    await expect(proceed).toBeFocused()
    await expect(
        page.getByText(/original action is no longer available/),
    ).toHaveCount(0)
    assert.equal(requests.length, 1)
    await page.keyboard.press('Enter')
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Saved'])
    assert.equal(requests.length, 2)
    assert.deepEqual(requests[1].resolutions, {
        name: { token: 'changed', choice: 'draft' },
    })
})

test('saving a comparison goes through the original action confirmation and focuses invalid fields back in the form', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json:
                    requests.length === 1
                        ? {
                              result: null,
                              conflict: {
                                  fields: [
                                      {
                                          path: 'name',
                                          draft: 'Grace',
                                          saved: 'Sarah',
                                          token: 'changed',
                                      },
                                  ],
                              },
                          }
                        : { result: null, errors: { name: 'Already taken.' } },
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
                    editBaseline: 'opening',
                },
                schema: [
                    surfaceField('settings'),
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
                            content: {
                                schema: [
                                    defaultFooter({
                                        extras: [
                                            {
                                                type: 'button',
                                                key: 'footer.notify',
                                                props: {
                                                    label: 'Publish and notify',
                                                    submit: true,
                                                    arguments: { notify: true },
                                                },
                                            },
                                        ],
                                    }),
                                ],
                            },
                        },
                    ),
                ],
            },
        },
    )
    const input = page.getByRole('textbox')
    await input.fill('Grace')
    await page.evaluate(() =>
        window.openAction('settings.publish', { edition: 'spring' }),
    )
    const proceed = page.getByRole('button', { name: 'Proceed' })
    await page.getByRole('button', { name: 'Publish and notify' }).click()
    const review = page.getByRole('dialog', { name: /record changed/ })
    await review.getByRole('radio', { name: /Grace/ }).click()
    await review.getByRole('button', { name: 'Publish' }).click()
    await expect(proceed).toBeVisible()
    assert.equal(requests.length, 1)
    await proceed.click()
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('Grace')
    assert.deepEqual(requests[0].arguments, {
        publish: true,
        edition: 'spring',
        notify: true,
    })
    assert.deepEqual(requests[1].arguments, {
        publish: true,
        edition: 'spring',
    })
    assert.deepEqual(requests[1].resolutions, {
        name: { token: 'changed', choice: 'draft' },
    })
})

test('a live field reveals another field without replacing the original values used in review', async (context) => {
    const requests = []
    const name = surfaceField('settings')
    name.props.live = { onBlur: true }
    name.props.label = 'Title'
    const initial = repeater(['first'])
    const extended = repeater(['first', 'second'])
    initial.props.itemIdentity = extended.props.itemIdentity = 'id'
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'afterStateUpdated')
                return route.fulfill({
                    json: {
                        result: null,
                        state: {
                            name: 'Normalized',
                            members: ['first', 'second'],
                            'members.first.id': 2,
                            'members.first.name': 'Replacement',
                            'members.second.id': 3,
                            'members.second.name': 'New member',
                        },
                        schema: [name, extended],
                        editBaseline: 'extended',
                    },
                })
            return route.fulfill({
                json: {
                    result: null,
                    conflict: {
                        fields: [
                            'name',
                            'members.first.name',
                            'members.second.name',
                        ].map((path) => ({
                            path,
                            token: path,
                            saved: 'Concurrent',
                            draft: request.state[path],
                        })),
                    },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: {
                        name: 'Opening',
                        members: ['first'],
                        'members.first.id': 1,
                        'members.first.name': 'Previous member',
                    },
                    submitActionLabel: 'Save',
                    editBaseline: 'opening',
                },
                schema: [name, initial],
            },
        },
    )
    const input = page.getByRole('textbox', { name: 'Title' })
    await input.fill('New name')
    await input.blur()
    const members = page.getByRole('textbox', { name: 'Member name' })
    await expect(members.last()).toHaveValue('New member')
    await members.first().fill('Replacement edit')
    await members.last().fill('New edit')
    await page.getByRole('button', { name: 'Save' }).click()
    const review = page.getByRole('dialog')
    await expect(review).toContainText('Originally: Opening')
    await expect(review).toContainText('Originally: New member')
    await expect(review).not.toContainText('Previous member')
    assert.deepEqual(
        requests.map(({ editBaseline }) => editBaseline),
        ['opening', 'extended'],
    )
    assert.equal(requests[1].state['members.second.name'], 'New edit')
})

test('a structural conflict retains the draft for manual comparison without offering a force save', async (context) => {
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    conflict: { reason: 'structure', fields: [] },
                },
            }),
        { state: { name: 'Before' }, component: surfaceField('settings') },
    )
    await page.getByRole('textbox').fill('Still here')
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(
        page.getByText(/Open the latest version in a new tab/),
    ).toBeVisible()
    await expect(page.getByRole('textbox')).toHaveValue('Still here')
    await expect(page.getByRole('radio')).toHaveCount(0)
    await expect(save).toBeDisabled()
})

test('later typing stays focused and a changed refill needs explicit review before another save', async (context) => {
    const requests = []
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const schema = [surfaceField('settings')]
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            await release.promise
            const state =
                requests.length === 1 ? { name: 'Concurrent' } : request.state
            await route.fulfill({
                json: {
                    result: null,
                    submitted: { state, schema, editBaseline: 'next' },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Before' },
                    submitActionLabel: 'Save',
                    successNotification: { title: 'Saved' },
                    editBaseline: 'start',
                },
                schema,
            },
        },
    )
    const save = page.getByRole('button', { name: 'Save' })
    const input = page.getByRole('textbox')
    await save.click()
    await expect.poll(() => requests.length).toBe(1)
    await input.fill('Typed while saving')
    release.resolve()
    await expect(page.getByText(/more changes while saving/)).toBeVisible()
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('Typed while saving')
    await expect(save).toBeDisabled()
    await page.getByRole('radio', { name: 'Saved version' }).click()
    await expect(input).toHaveValue('Concurrent')
    await page.getByRole('radio', { name: 'Your draft' }).click()
    await expect(input).toHaveValue('Typed while saving')
    assert.deepEqual(
        await page
            .locator('form')
            .evaluate((form) => new FormData(form).getAll('name')),
        ['Typed while saving'],
    )
    await save.click()
    await expect(
        page
            .getByRole('region', { name: 'Notifications' })
            .getByRole('listitem'),
    ).toHaveText(['Saved'])
    assert.equal(requests[1].editBaseline, 'next')
    assert.equal('resolutions' in requests[1], false)
    assert.equal(requests[1].state.name, 'Typed while saving')
})

test('a single-select refill keeps both late choices in the original multiple editor for manual comparison', async (context) => {
    const release = Promise.withResolvers()
    const requests = []
    context.after(() => release.resolve())
    const topics = {
        type: 'select',
        key: 'settings.topics',
        props: {
            name: 'topics',
            label: 'Topics',
            multiple: true,
            options: [
                { value: 'one', label: 'One' },
                { value: 'two', label: 'Two' },
            ],
        },
    }
    const page = await renderRepeater(
        context,
        async (route) => {
            requests.push(route.request().postDataJSON())
            await release.promise
            return route.fulfill({
                json: {
                    result: null,
                    submitted: {
                        state: { topics: 'one' },
                        schema: [
                            {
                                ...topics,
                                props: { ...topics.props, multiple: false },
                            },
                        ],
                        editBaseline: 'next',
                    },
                },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { topics: ['one'] },
                    submitActionLabel: 'Save',
                    editBaseline: 'opening',
                },
                schema: [topics],
            },
        },
    )
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect.poll(() => requests[0]?.state.topics).toEqual(['one'])
    const control = page.getByRole('combobox', { name: 'Topics' })
    await control.click()
    await page.getByRole('option', { name: 'Two' }).click()
    await control.press('Escape')
    release.resolve()
    await expect(page.getByText(/earlier changes were saved/)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Remove One' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Remove Two' })).toBeVisible()
    await expect(save).toBeDisabled()
})

for (const replace of [false, true]) {
    test(`a protected modal keeps later typing instead of ${replace ? 'replacing the editor' : 'closing by default'} without an unsaved changes alert`, async (context) => {
        const requests = []
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const editor = modalButton('settings.edit')
        const schema = [
            surfaceField(),
            {
                type: 'editable-field',
                key: 'editor.notes',
                props: { name: 'notes', label: 'Notes' },
            },
        ]
        const content = surfaceContent({ name: 'Before', notes: '' }, schema)
        content.schema[0].props.editBaseline = 'opening'
        editor.surfaces.modal.content = content
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON().arguments.request
                requests.push(request)
                await release.promise
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            submitted: {
                                state: request.state,
                                schema,
                                editBaseline: 'next',
                            },
                            completion: { close: true },
                            ...(replace && requests.length === 1
                                ? { replacement: { action: 'another' } }
                                : {}),
                        },
                    },
                })
            },
            { component: editor },
        )
        await page.getByRole('button', { name: 'Edit', exact: true }).click()
        const dialog = page.getByRole('dialog')
        const apply = dialog.getByRole('button', { name: 'Apply' })
        const notes = dialog.getByRole('textbox', { name: 'Notes' })
        await dialog
            .getByRole('textbox', { name: 'Member name' })
            .fill('Submitted')
        await apply.click()
        await expect.poll(() => requests.length).toBe(1)
        await notes.fill('Later')
        release.resolve()
        await expect(
            dialog.getByText(/earlier changes were saved/),
        ).toBeVisible()
        await expect(dialog.getByText(/Select a value/)).toHaveCount(0)
        await expect(dialog.getByRole('radio')).toHaveCount(0)
        await expect(notes).toHaveText('Later')
        await expect(notes).toBeFocused()
        await expect(apply).toBeEnabled()
        await apply.click()
        await expect(dialog).toHaveCount(0)
        assert.equal(requests[1].editBaseline, 'next')
        assert.deepEqual(requests[1].state, {
            name: 'Submitted',
            notes: 'Later',
        })
        assert.deepEqual(requests[1].updated, ['notes'])
        assert.equal('resolutions' in requests[1], false)
    })
}

for (const [later, result, expected] of [
    ['Later', 'saved', 'keeps a draft of unsaved typing'],
    ['Saved', 'saved', 'opens the replacement when the typing was saved'],
    ['Submitted', 'conflict', 'keeps the unsaved draft on conflict'],
    ['Submitted', 'unavailable', 'drops an inaccessible draft'],
]) {
    test(`removing the protected editor's trigger ${expected}`, async (context) => {
        const requests = []
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const editor = modalButton('settings.edit')
        editor.props.successRedirectUrl = '#finished'
        const schema = [
            {
                type: 'section',
                key: 'editor.details',
                props: {
                    heading: 'Details',
                    collapsible: true,
                    collapsed: true,
                },
                schema: [
                    surfaceField(),
                    {
                        type: 'editable-field',
                        key: 'editor.notes',
                        props: { name: 'notes', label: 'Notes' },
                    },
                    {
                        type: 'text-input',
                        key: 'editor.passcode',
                        props: {
                            name: 'passcode',
                            label: 'Passcode',
                            type: 'password',
                        },
                    },
                    {
                        type: 'hidden',
                        key: 'editor.hidden',
                        props: { name: 'hidden' },
                    },
                ],
            },
        ]
        const name = 'Long name '.repeat(100)
        const state = {
            name,
            notes: 'Before',
            passcode: 'private passcode',
            hidden: 'private hidden',
        }
        const content = surfaceContent(state, schema)
        content.schema[0].props.editBaseline = 'opening'
        editor.surfaces.modal.content = content
        const review = confirmedButton(
            'settings.review',
            { label: 'Review', hiddenTrigger: true },
            { props: { heading: 'Publish now?', cancelActionLabel: 'Back' } },
        )
        const responses = {
            saved: {
                submitted: {
                    state: { ...state, notes: 'Saved' },
                    schema,
                    editBaseline: 'next',
                },
                completion: { close: true },
                replacement: { action: 'review' },
            },
            unavailable: { conflict: { fields: [], reason: 'unavailable' } },
            conflict: {
                conflict: {
                    fields: [
                        {
                            path: 'notes',
                            token: 'changed',
                            saved: 'Remote',
                            draft: 'Submitted',
                        },
                    ],
                },
            },
        }
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                await release.promise
                if (request.method === 'submit')
                    return route.fulfill({
                        json: {
                            result: null,
                            submitted: { state: request.state, schema: [] },
                        },
                    })
                return route.fulfill({
                    json: {
                        schema: [surfaceField('settings'), review],
                        state: { name: 'Applied' },
                        result: { result: null, ...responses[result] },
                    },
                })
            },
            { component: editor, state: { name: 'Team' } },
        )
        const trigger = page.locator('[data-fi-action="settings.edit"]')
        await trigger.click()
        const dialog = page.getByRole('dialog')
        await dialog.getByRole('button', { name: /Details/ }).click()
        const notes = dialog.getByRole('textbox', { name: 'Notes' })
        await notes.fill('Submitted')
        await dialog.getByRole('button', { name: 'Apply' }).click()
        await expect.poll(() => requests.length).toBe(1)
        assert.equal(requests[0].arguments.request.state.notes, 'Submitted')
        if (later !== 'Submitted') await notes.fill(later)
        release.resolve()
        await expect(trigger).toHaveCount(0)
        const replacement = page.getByRole('alertdialog')
        if (result === 'unavailable') {
            await expect(dialog).toHaveCount(0)
        } else if (later !== 'Saved') {
            await expect(notes).toBeVisible()
            await expect(notes).toHaveText(later)
            await expect(dialog).not.toContainText(/private/)
            await expect(dialog.getByLabel('Passcode')).toBeDisabled()
            const input = dialog.getByRole('textbox', { name: 'Member name' })
            await dialog.getByRole('button', { name: 'Discard draft' }).focus()
            await page.keyboard.press('Tab')
            await expect(input).toBeFocused()
            await page.keyboard.press('ControlOrMeta+A')
            assert.equal(
                await page.evaluate(() => window.getSelection().toString()),
                name,
            )
            await page.keyboard.press('ControlOrMeta+C')
            await page.keyboard.type('Overwrite')
            await expect(input).toHaveValue(name)
            await page.keyboard.press('Tab')
            await expect(notes).toBeFocused()
            await page.keyboard.press('ControlOrMeta+A')
            assert.equal(
                await page.evaluate(() => window.getSelection().toString()),
                later,
            )
            await page.keyboard.press('ControlOrMeta+V')
            await page.keyboard.type('Overwrite')
            await expect(notes).toHaveText(later)
            await expect(dialog).toContainText(
                result === 'conflict'
                    ? /Nothing was saved/
                    : /earlier changes were saved/,
            )
            await expect(replacement).toHaveCount(0)
            await dialog
                .locator('form')
                .evaluate((form) => form.requestSubmit())
            await page.keyboard.press('Escape')
            await expect(notes).toHaveText(later)
            await dialog.getByRole('button', { name: 'Discard draft' }).click()
        } else {
            await expect(replacement).toBeVisible()
            await replacement.getByRole('button', { name: 'Back' }).click()
        }
        assert.equal(new URL(page.url()).hash, '')
        await expect(page.getByRole('textbox')).toHaveValue('Applied')
        await page.getByRole('button', { name: 'Save' }).click()
        await expect(
            page
                .getByRole('region', { name: 'Notifications' })
                .getByRole('listitem'),
        ).toHaveText(['Saved'])
        assert.deepEqual(
            requests.map(({ method }) => method),
            ['applySurface', 'submit'],
        )
        assert.deepEqual(requests[1].state, { name: 'Applied' })
        assert.deepEqual(requests[1].updated, [])
    })
}

for (const denial of ['unavailable', 403, 404]) {
    test(`a mounted conflict survives an operation refusal but losing record access (${denial}) removes only the mounted form`, async (context) => {
        const requests = []
        const surfaces = modalButton('settings').surfaces
        const content = surfaceContent({ name: 'Before' }, [surfaceField()])
        content.schema[0].props.editBaseline = 'editor-proof'
        surfaces.modal.content = content
        const page = await renderRepeater(
            context,
            (route) => {
                requests.push(route.request().postDataJSON())
                if (requests.at(-1).method === 'prepareSurface')
                    return route.fulfill({ status: 403, json: {} })
                if (requests.length === 2)
                    return route.fulfill({
                        status: denial === 404 ? 404 : 403,
                        headers: { 'x-FiLaMeNt-EdIt-ReFuSaL': 'operation' },
                        json: {},
                    })
                if (requests.length === 3 && typeof denial === 'number')
                    return route.fulfill({ status: denial, json: {} })
                const conflict =
                    requests.length === 1
                        ? {
                              fields: [
                                  {
                                      path: 'name',
                                      token: 'name-token',
                                      draft: 'Local',
                                      saved: 'Remote',
                                  },
                              ],
                          }
                        : { fields: [], reason: 'unavailable' }
                return route.fulfill({
                    json: { result: { result: null, conflict } },
                })
            },
            {
                inForm: false,
                component: {
                    type: 'form',
                    key: 'settings',
                    surfaces,
                    props: {
                        state: { name: 'Owner' },
                        submitActionLabel: 'Save settings',
                        editBaseline: 'owner-proof',
                    },
                    schema: [
                        surfaceField('settings'),
                        {
                            type: 'surface-launcher',
                            key: 'settings.launcher',
                            props: { ownerKey: 'settings' },
                        },
                    ],
                },
            },
        )
        await page.getByRole('button', { name: 'Open custom surface' }).click()
        const dialog = page.getByRole('dialog', { name: 'Edit', exact: true })
        const apply = dialog.getByRole('button', { name: 'Apply' })
        await dialog.getByRole('textbox').fill('Local')
        await apply.click()
        const review = page.getByRole('dialog', { name: /record changed/ })
        await expect(review.getByText(/Nothing was saved/)).toBeVisible()
        await review.getByRole('button', { name: 'Back to form' }).click()
        await expect(apply).toBeDisabled()
        const reopen = dialog.getByRole('button', { name: 'Review changes' })
        await reopen.click()
        const remote = review.getByRole('radio', { name: /Remote/ })
        await remote.click()
        await review.getByRole('button', { name: 'Apply' }).click()
        await expect(dialog.getByRole('alert')).toContainText(
            denial === 404 ? "couldn't be applied" : "aren't allowed",
        )
        await expect(dialog.getByRole('textbox')).toHaveValue('Local')
        await reopen.click()
        await expect(remote).toBeChecked()
        await page.keyboard.press('Escape')
        await expect(reopen).toBeFocused()
        await expect(apply).toBeEnabled()
        await apply.click()
        await expect(dialog.getByRole('alert')).toContainText(
            'Record unavailable',
        )
        await expect(dialog.locator('form')).toHaveCount(0)
        await expect(dialog).not.toContainText(/Remote|Local|Before/)
        await expect(apply).toBeDisabled()
        await dialog.getByRole('button', { name: 'Cancel' }).click()
        await expect(dialog).toHaveCount(0)
        await expect(page.getByRole('textbox')).toHaveValue('Owner')
        assert.deepEqual(
            requests.map(({ method }) => method),
            ['applySurface', 'applySurface', 'applySurface'],
        )
        for (const request of requests) {
            assert.equal(request.editBaseline, 'owner-proof')
            assert.equal('resolutions' in request, false)
            assert.equal(request.arguments.request.editBaseline, 'editor-proof')
        }
        assert.deepEqual(requests[1].arguments.request.resolutions, {
            name: { token: 'name-token', choice: 'saved' },
        })
        assert.deepEqual(
            requests[2].arguments.request.resolutions,
            requests[1].arguments.request.resolutions,
        )

        await page.getByRole('button', { name: 'Open custom surface' }).click()
        await expect(
            dialog.getByRole('button', { name: 'Try again' }),
        ).toBeVisible()
        await expect(dialog.locator('form')).toHaveCount(0)
        assert.equal(requests[3].method, 'prepareSurface')
        assert.equal('editBaseline' in requests[3], false)
    })
}
