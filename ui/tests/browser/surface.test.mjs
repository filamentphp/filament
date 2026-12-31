import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

for (const slideOver of [false, true]) {
    test(`schema surfaces isolate drafts, validate and apply nested edits one level at a time (${slideOver ? 'slideover' : 'modal'})`, async (context) => {
        const requests = []
        let applies = 0
        let release
        const applying = new Promise((resolve) => (release = resolve))
        context.after(() => release())
        const nestedApplying = Promise.withResolvers()
        context.after(() => nestedApplying.resolve())
        const field = (key, name = 'name') => ({
            type: 'text-input',
            key,
            props: {
                name,
                label: 'Member name',
                type: 'text',
                required: true,
                disabled: false,
                helperText: null,
                live: null,
            },
        })
        const surface = (label, key) => {
            const button = modalButton(key, { label })
            button.surfaces.modal.props.slideOver =
                key === 'settings.edit' ? slideOver : !slideOver
            return button
        }
        const edit = surface('Edit member', 'settings.edit')
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'prepareSurface') {
                    return route.fulfill({
                        json: {
                            result: {
                                heading: 'Edit Alex',
                                ...surfaceContent(request.state, [
                                    field('editor.name'),
                                    surface('Edit name', 'editor.edit-name'),
                                ]),
                            },
                        },
                    })
                }
                const inner = request.arguments.request
                if (request.method === 'readSurface') {
                    return route.fulfill({
                        json: {
                            result: {
                                result: surfaceContent(inner.state, [
                                    field('editor.name'),
                                ]),
                            },
                        },
                    })
                }
                if (inner.component === 'editor.edit-name') {
                    await nestedApplying.promise
                    return route.fulfill({
                        json: {
                            result: {
                                result: {
                                    result: false,
                                    submitted: {
                                        state: inner.arguments.request.state,
                                        schema: [field('editor.name')],
                                    },
                                    completion: { close: true },
                                },
                                state: {
                                    name: inner.arguments.request.state.name,
                                },
                                schema: [
                                    field('editor.name'),
                                    surface('Edit name', 'editor.edit-name'),
                                ],
                            },
                        },
                    })
                }
                if (!inner.state.name)
                    return route.fulfill({
                        json: {
                            result: {
                                result: null,
                                errors: { name: 'Enter a name.' },
                            },
                        },
                    })
                if (++applies === 1) {
                    await applying
                    // A known rejection allows another submission. A server error doesn't.
                    return route.fulfill({ status: 422, json: {} })
                }
                return route.fulfill({
                    json: {
                        result: {
                            result: false,
                            submitted: {
                                state: inner.state,
                                schema: [
                                    field('editor.name'),
                                    surface('Edit name', 'editor.edit-name'),
                                ],
                            },
                            completion: { close: true },
                        },
                        state: { name: inner.state.name },
                    },
                })
            },
            {
                direction: slideOver ? 'rtl' : 'ltr',
                state: { name: 'Unsaved parent' },
                component: {
                    type: 'section',
                    props: { heading: 'Members', description: null },
                    schema: [field('settings.name'), edit],
                },
            },
        )
        const parentName = page.getByRole('textbox', {
            name: 'Member name',
            exact: true,
        })
        const trigger = page.getByRole('button', {
            name: 'Edit member',
            exact: true,
        })
        const outer = page.getByRole('dialog', {
            name: 'Edit Alex',
            exact: true,
        })
        await trigger.click()
        await expect(outer.getByRole('textbox')).toHaveValue('Unsaved parent')
        const outerBounds = await outer.boundingBox()
        assert.equal(
            outerBounds.height === page.viewportSize().height,
            slideOver,
        )
        if (slideOver) assert.equal(outerBounds.x, 0)
        await outer.getByRole('textbox').fill('Discarded')
        await outer.getByRole('button', { name: 'Cancel', exact: true }).click()
        await expect(outer).toHaveCount(0)
        await expect(trigger).toBeFocused()
        await expect(parentName).toHaveValue('Unsaved parent')
        assert.equal(requests.length, 1)
        await trigger.click()
        await outer.getByRole('textbox').fill('')
        await outer.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(outer.getByRole('textbox')).toHaveAttribute(
            'aria-invalid',
            'true',
        )
        await expect(outer.getByRole('textbox')).toBeFocused()
        await outer.getByRole('textbox').fill('Outer draft')
        const nestedTrigger = outer.getByRole('button', {
            name: 'Edit name',
            exact: true,
        })
        await nestedTrigger.click()
        const nested = page.getByRole('dialog', {
            name: 'Edit name',
            exact: true,
        })
        await expect(nested.getByRole('textbox')).toHaveValue('Outer draft')
        const nestedBounds = await nested.boundingBox()
        assert.equal(
            nestedBounds.height === page.viewportSize().height,
            !slideOver,
        )
        if (!slideOver)
            assert.equal(
                nestedBounds.x + nestedBounds.width,
                page.viewportSize().width,
            )
        await nested.getByRole('textbox').fill('Nested draft')
        await nested.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(nested.getByRole('textbox')).toBeDisabled()
        // The modal layer keeps ancestors inert without disabling the return-focus target.
        await expect(
            outer.getByRole('textbox', { includeHidden: true }),
        ).toBeEnabled()
        nestedApplying.resolve()
        await expect(
            page.getByRole('dialog', {
                name: 'Edit name',
                exact: true,
                includeHidden: true,
            }),
        ).toHaveCount(0)
        assert.equal(requests[4].method, 'surface')
        assert.equal(requests[4].updated, undefined)
        assert.equal(requests[4].arguments.request.method, 'applySurface')
        assert.deepEqual(requests[4].arguments.request.updated, ['name'])
        assert.deepEqual(requests[4].arguments.request.state, {
            name: 'Outer draft',
        })
        await context.test(
            'restores focus to the nested trigger after Apply',
            async () => {
                await expect(nestedTrigger).toBeFocused()
            },
        )
        await expect(outer.getByRole('textbox')).toHaveValue('Nested draft')
        await outer.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(outer.getByRole('textbox')).toBeDisabled()
        await expect(
            outer.getByRole('button', { name: 'Apply', exact: true }),
        ).toHaveAttribute('aria-busy', 'true')
        await expect(
            outer.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeDisabled()
        await page.keyboard.press('Escape')
        await expect(outer).toBeVisible()
        release()
        await expect(outer.getByRole('textbox')).toBeEnabled()
        await expect(outer.getByRole('alert')).not.toBeEmpty()
        await expect(outer.getByRole('textbox')).toHaveValue('Nested draft')
        await outer.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(outer).toHaveCount(0)
        await expect(parentName).toHaveValue('Nested draft')
        await expect(trigger).toBeFocused()
        assert.equal(requests.length, 7)
        assert(
            requests.every(
                (request) =>
                    request.component === 'settings.edit' &&
                    [
                        'prepareSurface',
                        'readSurface',
                        'surface',
                        'applySurface',
                    ].includes(request.method),
            ),
        )
    })
}

for (const status of [422, 500]) {
    test(`an isolated descendant write failing ${status} leaves the parent pending changes intact`, async (context) => {
        const requests = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'prepareSurface') {
                    return route.fulfill({
                        json: {
                            result: surfaceContent({ name: 'Draft' }, [
                                surfaceField(),
                                {
                                    type: 'button',
                                    key: 'editor.change',
                                    props: {
                                        label: 'Change draft',
                                        action: {
                                            method: 'change',
                                            writing: true,
                                        },
                                    },
                                },
                            ]),
                        },
                    })
                }
                if (request.method === 'surface') {
                    return route.fulfill({
                        status,
                        json:
                            status === 422
                                ? { errors: { name: 'Rejected draft.' } }
                                : {},
                    })
                }
                return route.fulfill({ json: { result: null } })
            },
            {
                state: { name: 'Parent' },
                component: {
                    type: 'section',
                    props: {},
                    schema: [
                        surfaceField('settings'),
                        modalButton('settings.edit'),
                    ],
                },
            },
        )
        const parent = page.getByRole('textbox')
        await parent.fill('Pending parent')
        await page.getByRole('button', { name: 'Edit', exact: true }).click()
        const dialog = page.getByRole('dialog')
        await dialog.getByRole('textbox').fill('Pending descendant')
        await dialog
            .getByRole('button', { name: 'Change draft', exact: true })
            .click()
        await expect(dialog.getByRole('alert').first()).not.toBeEmpty()
        await expect(dialog.getByRole('textbox')).toHaveValue(
            'Pending descendant',
        )
        assert.equal(requests[1].method, 'surface')
        assert.equal(requests[1].updated, undefined)
        assert.equal(requests[1].old, undefined)
        assert.deepEqual(requests[1].state, { name: 'Pending parent' })
        assert.deepEqual(requests[1].arguments, {
            surface: 'modal',
            key: 'modal',
            mount: {},
            request: {
                component: 'editor.change',
                form: 'editor',
                method: 'change',
                state: { name: 'Pending descendant' },
                arguments: {},
                updated: ['name'],
                old: { name: 'Draft' },
            },
        })
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(dialog).toHaveCount(0)
        await expect(parent).toHaveValue('Pending parent')
        await page.getByRole('button', { name: 'Save', exact: true }).click()
        await expect.poll(() => requests.length).toBe(3)
        assert.equal(requests[2].method, 'submit')
        assert.deepEqual(requests[2].updated, ['name'])
        assert.deepEqual(requests[2].old, { name: 'Parent' })
        assert.deepEqual(requests[2].state, { name: 'Pending parent' })
    })
}

test('an action footer can override the alignment of its modal', async (context) => {
    const component = modalButton('settings.edit')
    const modal = component.surfaces.modal
    modal.props.alignment = 'start'
    modal.content = surfaceContent({ name: 'Ada' }, [surfaceField()])
    modal.content.schema[1].schemaLayout = { alignment: 'end' }
    const page = await renderRepeater(context, undefined, {
        state: {},
        component,
    })
    await addTheme(page)
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const apply = await dialog
        .getByRole('button', { name: 'Apply' })
        .boundingBox()
    const cancel = await dialog
        .getByRole('button', { name: 'Cancel' })
        .boundingBox()
    const field = await dialog.getByRole('textbox').boundingBox()
    expect(apply.x).toBeGreaterThan(cancel.x)
    expect(apply.x + apply.width).toBeCloseTo(field.x + field.width, 0)
})

test('a custom footer submits the primary action form and exposes general rejection errors for retry', async (context) => {
    const component = modalButton('settings.edit')
    const members = repeater(['ada'], { root: 'editor' })
    members.props.itemIdentity = '_record'
    members.schema[0].schema[0].hiddenWhen = {
        eq: [{ state: 'name' }, { value: 'Ada' }],
    }
    const content = surfaceContent(
        {
            name: 'Ada',
            members: ['ada'],
            'members.ada._record': '1',
            'members.ada.name': 'Ada',
        },
        [
            surfaceField(),
            members,
            ...Array.from({ length: 12 }, (_, index) => ({
                type: 'text',
                props: { content: `Membership condition ${index + 1}` },
            })),
        ],
    )
    content.schema[1].schema[0].props.submit = true
    content.schema[1].schemaLayout = { columns: { default: 2 }, gap: 'none' }
    component.surfaces.modal.content = content
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json: {
                    result:
                        requests.length === 1
                            ? {
                                  result: null,
                                  errors: {
                                      membership: 'Team capacity reached.',
                                      name: 'Choose another name.',
                                      'members.ada.name': 'Duplicate member.',
                                      'members.ada._record': 'Record changed.',
                                  },
                              }
                            : {
                                  result: null,
                                  submitted: {
                                      state: { name: 'Grace' },
                                      schema: [surfaceField()],
                                  },
                                  completion: { close: true },
                              },
                    state: {},
                },
            })
        },
        { state: {}, component },
    )
    await addTheme(page)
    await page.setViewportSize({ width: 390, height: 540 })
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const apply = dialog.getByRole('button', { name: 'Apply' })
    await expect(apply).not.toBeInViewport()
    const cancel = dialog.getByRole('button', { name: 'Cancel' })
    const submitBox = await apply.boundingBox()
    const cancelBox = await cancel.boundingBox()
    const fieldBox = await dialog.getByRole('textbox').first().boundingBox()
    assert.equal(submitBox.x, fieldBox.x)
    assert.equal(cancelBox.x, fieldBox.x + fieldBox.width / 2)
    await apply.click()
    const summary = dialog
        .getByRole('alert')
        .filter({ hasText: 'Team capacity reached.' })
    await expect(summary).toBeVisible()
    await expect(summary).toContainText('Duplicate member.')
    await expect(summary).toContainText('Record changed.')
    // The field beside the summary already shows its own error.
    await expect(summary).not.toContainText('Choose another name.')
    await expect(dialog.getByRole('textbox')).toBeFocused()
    await expect(dialog.getByRole('textbox')).toBeInViewport({ ratio: 1 })
    await expect(dialog.getByRole('textbox')).toHaveAccessibleDescription(
        'Choose another name.',
    )
    await assertAccessible(page)
    await dialog.getByRole('textbox').fill('Grace')
    await expect(
        dialog.getByRole('textbox').last(),
    ).toHaveAccessibleDescription('Duplicate member.')
    await apply.click()
    await expect(dialog).toHaveCount(0)
    assert.deepEqual(
        requests.map(({ method, arguments: { request } }) => [
            method,
            request.component,
            request.state.name,
        ]),
        [
            ['applySurface', 'editor', 'Ada'],
            ['applySurface', 'editor', 'Grace'],
        ],
    )
})

test('a false application result is accepted and accepted-stay retains the normalized draft for another footer submit', async (context) => {
    const requests = []
    const edit = modalButton('settings.edit')
    edit.props.arguments = { name: 'Parent' }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent({ name: 'Ada' }, [
                            surfaceField(),
                        ]),
                    },
                })
            }
            const state = { name: request.arguments.request.state.name.trim() }
            edit.props.arguments = state
            return route.fulfill({
                json: {
                    result: {
                        result: false,
                        submitted: { state, schema: [surfaceField()] },
                        completion: { close: requests.length === 3 },
                    },
                    schema: [edit],
                    state,
                },
            })
        },
        { state: { name: 'Parent' }, component: edit },
    )
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox').fill('  Accepted draft  ')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog.getByRole('textbox')).toHaveValue('Accepted draft')
    await expect(dialog.getByRole('textbox')).toBeEnabled()
    await expect(
        dialog.getByRole('alert').filter({ hasText: /\S/ }),
    ).toHaveCount(0)
    await dialog.getByRole('textbox').fill('Second draft')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    assert.deepEqual(
        requests.map(({ method }) => method),
        ['prepareSurface', 'applySurface', 'applySurface'],
    )
    assert.equal(requests[1].arguments.request.component, 'editor')
    assert.equal(requests[1].arguments.request.method, 'submit')
    assert.deepEqual(requests[2].arguments.mount, { name: 'Parent' })
    assert.deepEqual(requests[2].arguments.request.updated, ['name'])
    assert.deepEqual(requests[2].arguments.request.old, {
        name: 'Accepted draft',
    })
})

test('a serialized read-only surface has no closed DOM, opens without a request and closes from its footer locally', async (context) => {
    const requests = []
    const component = modalButton('preview', { label: 'Preview' })
    component.surfaces.modal.applyForm = null
    component.surfaces.modal.content = {
        schema: [
            { type: 'text', props: { content: 'Serialized preview body' } },
            {
                ...surfaceContent().schema[1],
                schema: [surfaceContent().schema[1].schema[1]],
            },
        ],
    }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({ json: { result: null } })
        },
        { component, inForm: false },
    )
    await expect(
        page.getByRole('button', { name: 'Preview', exact: true }),
    ).toBeVisible()
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        0,
    )
    await expect(
        page.getByText('Serialized preview body', { exact: true }),
    ).toHaveCount(0)
    const preview = page.getByRole('button', { name: 'Preview', exact: true })
    // Activating an action need not move focus to it first.
    await preview.evaluate((button) => button.click())
    const dialog = page.getByRole('dialog', { name: 'Preview', exact: true })
    await expect(dialog).toContainText('Serialized preview body')
    await expect(
        dialog.getByRole('button', { name: 'Apply', exact: true }),
    ).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        0,
    )
    await expect(
        page.getByText('Serialized preview body', { exact: true }),
    ).toHaveCount(0)
    await expect(preview).toBeFocused()
    assert.deepEqual(requests, [])
})

for (const submit of ['Apply', 'Send receipt']) {
    test(`a custom launcher cannot repeat ${submit} after an inconclusive server error`, async (context) => {
        const component = {
            ...modalButton('custom'),
            type: 'surface-launcher',
            props: {},
        }
        component.surfaces.modal.content = surfaceContent()
        component.surfaces.modal.content.schema.unshift({
            type: 'form',
            key: 'receipt',
            props: { state: {}, submitActionLabel: 'Send receipt' },
            schema: [],
        })
        const page = await renderRepeater(
            context,
            (route) => route.fulfill({ status: 500, json: {} }),
            { component, inForm: false },
        )
        const trigger = page.getByRole('button', {
            name: 'Open custom surface',
        })
        const dialog = page.getByRole('dialog')
        await trigger.click()
        const button = dialog.getByRole('button', { name: submit })
        await button.click()
        await expect(
            dialog.getByRole('alert').filter({ hasText: "couldn't confirm" }),
        ).toBeVisible()
        await expect(button).toBeDisabled()
        await dialog.getByRole('button', { name: 'Cancel' }).click()
        await expect(
            page.getByRole('dialog', { includeHidden: true }),
        ).toHaveCount(0)
        await trigger.click()
        if (submit === 'Apply') {
            await expect(dialog).toHaveCount(0)
        } else {
            await expect(button).toBeDisabled()
            await expect(
                dialog.getByRole('button', { name: 'Apply' }),
            ).toBeEnabled()
        }
    })
}

test('a keyed custom component opens its own registered surface with captured mount arguments', async (context) => {
    const requests = []
    const component = {
        ...modalButton('custom'),
        type: 'surface-launcher',
        props: {},
    }
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({
                json: {
                    result: surfaceContent({ name: 'Custom draft' }, [
                        surfaceField(),
                    ]),
                },
            })
        },
        { component, inForm: false },
    )
    const trigger = page.getByRole('button', {
        name: 'Open custom surface',
        exact: true,
    })
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('textbox')).toHaveValue('Custom draft')
    assert.deepEqual(requests, [
        {
            component: 'custom',
            method: 'prepareSurface',
            state: {},
            arguments: {
                surface: 'modal',
                key: 'modal',
                mount: { source: 'custom' },
            },
        },
    ])
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(trigger).toBeFocused()
    assert.equal(requests.length, 1)
})

test('a custom surface owner retains its local state after Form submits remove and restore its last surface definition', async (context) => {
    const requests = []
    let submissions = 0
    const component = {
        ...modalButton('settings.launcher'),
        type: 'surface-launcher',
        props: {},
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'submit') submissions++
            return route.fulfill({
                json:
                    request.method === 'submit'
                        ? {
                              result: null,
                              submitted: {
                                  state: {},
                                  schema: [
                                      submissions === 2
                                          ? {
                                                type: component.type,
                                                key: component.key,
                                                props: component.props,
                                            }
                                          : component,
                                      {
                                          type: 'text',
                                          props: {
                                              content: `Submission ${submissions} completed`,
                                          },
                                      },
                                  ],
                              },
                          }
                        : {
                              result: surfaceContent({ name: 'Custom draft' }, [
                                  surfaceField(),
                              ]),
                          },
            })
        },
        { component, state: {} },
    )
    const count = page.getByRole('status', {
        name: 'Launcher count',
        exact: true,
    })
    const increment = page.getByRole('button', {
        name: 'Increment launcher count',
        exact: true,
    })
    await increment.click()
    await expect(count).toHaveText('1')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(
        page.getByText('Submission 1 completed', { exact: true }),
    ).toBeVisible()
    await expect(
        page.getByRole('status', { name: 'Launcher count', exact: true }),
    ).toHaveText('1')
    await expect.poll(() => requests.length).toBe(1)
    for (const submission of [2, 3]) {
        await increment.click()
        await expect(count).toHaveText(String(submission))
        await page.getByRole('button', { name: 'Save', exact: true }).click()
        await expect(
            page.getByText(`Submission ${submission} completed`, {
                exact: true,
            }),
        ).toBeVisible()
        await expect(count).toHaveText(String(submission))
        await expect(
            page.getByRole('dialog', { includeHidden: true }),
        ).toHaveCount(0)
    }
    await increment.click()
    await expect(count).toHaveText('4')
    await page
        .getByRole('button', { name: 'Open custom surface', exact: true })
        .click()
    await expect(page.getByRole('dialog').getByRole('textbox')).toHaveValue(
        'Custom draft',
    )
    assert.deepEqual(
        requests.map(({ method }) => method),
        ['submit', 'submit', 'submit', 'prepareSurface'],
    )
})

for (const argumentFailure of ['clone', 'collision']) {
    test(`a custom launcher catches an argument ${argumentFailure} failure synchronously and can still open its surface`, async (context) => {
        const requests = []
        const launcher = {
            ...modalButton('settings.members.ada.launcher'),
            type: 'surface-launcher',
            props: { argumentFailure },
        }
        const component = repeater(['ada'])
        component.props.itemIdentity = '_record'
        component.schema[0].schema.push(launcher)
        const page = await renderRepeater(
            context,
            (route) => {
                requests.push(route.request().postDataJSON())
                return route.fulfill({ json: { result: surfaceContent() } })
            },
            {
                component,
                state: {
                    members: ['ada'],
                    'members.ada.name': 'Ada',
                    'members.ada._record': 7,
                },
            },
        )
        const errors = []
        page.on('pageerror', (error) => errors.push(error.message))
        await page
            .getByRole('button', { name: 'Open invalid surface', exact: true })
            .click()
        await expect(
            page.getByRole('status', { name: 'Launcher error', exact: true }),
        ).not.toBeEmpty()
        await expect(
            page.getByRole('dialog', { includeHidden: true }),
        ).toHaveCount(0)
        assert.equal(requests.length, 0)
        await page
            .getByRole('button', {
                name: 'Increment launcher count',
                exact: true,
            })
            .click()
        await expect(
            page.getByRole('status', { name: 'Launcher count', exact: true }),
        ).toHaveText('1')
        await page
            .getByRole('button', { name: 'Open custom surface', exact: true })
            .click()
        const dialog = page.getByRole('dialog')
        await expect(
            dialog.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeVisible()
        assert.equal(requests.length, 1)
        assert.deepEqual(requests[0].arguments.mount, {
            source: 'custom',
            identity: 7,
        })
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(dialog).toHaveCount(0)
        assert.deepEqual(errors, [])
    })
}

for (const replacement of [false, true]) {
    test(`a queued Apply is cancelled when a live response ${replacement ? 'replaces' : 'removes'} the form’s surface`, async (context) => {
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const requests = []
        const surfaces = modalButton('settings').surfaces
        surfaces.modal.content = surfaceContent({ name: 'Draft' }, [
            surfaceField(),
        ])
        const field = surfaceField('settings')
        field.props.live = { debounce: 0 }
        const page = await renderRepeater(
            context,
            async (route) => {
                requests.push(route.request().postDataJSON().method)
                await release.promise
                return route.fulfill({
                    json: {
                        result: null,
                        surfaces: replacement
                            ? { modal: { ...surfaces.modal, key: 'new' } }
                            : {},
                    },
                })
            },
            {
                inForm: false,
                component: {
                    type: 'form',
                    key: 'settings',
                    surfaces,
                    props: {
                        state: { name: 'Initial' },
                        submitActionLabel: 'Save settings',
                    },
                    schema: [
                        field,
                        {
                            type: 'surface-launcher',
                            key: 'settings.launcher',
                            props: { ownerKey: 'settings' },
                        },
                    ],
                },
            },
        )
        await page.getByRole('textbox').fill('New name')
        await expect.poll(() => requests.length).toBe(1)
        await page.getByRole('button', { name: 'Open custom surface' }).click()
        const dialog = page.getByRole('dialog')
        await dialog.getByRole('button', { name: 'Apply' }).click()
        await expect(dialog.getByRole('textbox')).toBeDisabled()
        release.resolve()
        await expect(dialog).toHaveCount(0)
        if (replacement) {
            await page
                .getByRole('button', { name: 'Open custom surface' })
                .click()
            await expect(
                dialog.getByRole('button', { name: 'Apply' }),
            ).toBeEnabled()
            await dialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click()
            await expect(dialog).toHaveCount(0)
        }
        await page.getByRole('button', { name: 'Save settings' }).click()
        await expect
            .poll(() => requests)
            .toEqual(['afterStateUpdated', 'submit'])
    })
}

test('an incomplete Apply response cannot remove the editor before it warns about the write', async (context) => {
    const surfaces = modalButton('settings').surfaces
    surfaces.modal.content = surfaceContent({ name: 'Draft' }, [surfaceField()])
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: { result: null } }),
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: { state: {}, submitActionLabel: 'Save settings' },
                surfaces,
                schema: [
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
    const dialog = page.getByRole('dialog')
    const apply = dialog.getByRole('button', { name: 'Apply' })
    await apply.click()
    await expect(dialog.getByRole('alert')).toContainText("couldn't confirm")
    await expect(apply).toBeDisabled()
})

test('a mounted save without a reload keeps the warning visible and blocks only the saved editor', async (context) => {
    const requests = []
    const surfaces = modalButton('settings').surfaces
    surfaces.modal.content = surfaceContent({ name: 'Draft' }, [surfaceField()])
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            return route.fulfill({
                json:
                    request.method === 'applySurface'
                        ? { result: { result: null, savedWithoutReload: true } }
                        : { result: null },
            })
        },
        {
            inForm: false,
            component: {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Before' },
                    submitActionLabel: 'Save settings',
                },
                surfaces,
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

    await page.getByRole('textbox').fill('Owner edit')
    await page.getByRole('button', { name: 'Open custom surface' }).click()
    const dialog = page.getByRole('dialog')
    const apply = dialog.getByRole('button', { name: 'Apply' })
    await apply.click()
    await expect(dialog.getByRole('alert')).toContainText(/saved.*reload/i)
    await expect(apply).toBeDisabled()
    await dialog.getByRole('textbox').press('Enter')
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Save settings' }).click()
    await expect
        .poll(() => requests.map(({ method }) => method))
        .toEqual(['applySurface', 'submit'])
    assert.deepEqual(requests[0].old, { name: 'Before' })
    assert.deepEqual(requests[1].updated, [])
    assert.deepEqual(requests[1].old, {})
})

test('a root Form-owned surface uses its unsaved state, reconciles Apply and refreshes, preserves or removes its definitions', async (context) => {
    const requests = []
    let applications = 0
    const serializedDefinition = (key, heading, name) => ({
        modal: {
            ...modalButton('settings').surfaces.modal,
            key,
            props: { heading },
            content: surfaceContent({ name }, [surfaceField()]),
        },
    })
    const component = {
        type: 'form',
        key: 'settings',
        props: { state: { name: 'Parent' }, submitActionLabel: 'Save' },
        surfaces: modalButton('settings').surfaces,
        schema: [
            surfaceField('settings'),
            {
                type: 'surface-launcher',
                key: 'settings.launcher',
                props: { ownerKey: 'settings' },
            },
        ],
    }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent(request.state, [surfaceField()]),
                    },
                })
            }
            if (request.method === 'applySurface') {
                applications++
                const state = {
                    name: request.arguments.request.state.name.trim(),
                }
                return route.fulfill({
                    json: {
                        result: {
                            result: false,
                            submitted: { state, schema: [surfaceField()] },
                            completion: { close: applications === 1 },
                        },
                        state,
                        ...(applications === 2
                            ? {
                                  surfaces: serializedDefinition(
                                      'modal',
                                      'Same-key owner',
                                      'Do not reset the accepted draft',
                                  ),
                              }
                            : applications === 3
                              ? {
                                    surfaces: serializedDefinition(
                                        'replacement',
                                        'Replacement owner',
                                        'Replacement serialized',
                                    ),
                                }
                              : {}),
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: null,
                    submitted: {
                        state: request.state,
                        schema: component.schema,
                    },
                    surfaces: serializedDefinition(
                        'modal',
                        'Serialized owner',
                        'Fresh serialized',
                    ),
                },
            })
        },
        { component, inForm: false },
    )
    const parent = page.getByRole('textbox')
    await parent.fill('Unsaved own draft')
    await page
        .getByRole('button', { name: 'Open custom surface', exact: true })
        .click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('textbox')).toHaveValue('Unsaved own draft')
    assert.deepEqual(requests[0], {
        component: 'settings',
        method: 'prepareSurface',
        state: { name: 'Unsaved own draft' },
        arguments: {
            surface: 'modal',
            key: 'modal',
            mount: { source: 'custom' },
        },
    })
    await dialog.getByRole('textbox').fill('  Applied own draft  ')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(parent).toHaveValue('Applied own draft')
    assert.equal(requests[1].component, 'settings')
    assert.equal(requests[1].method, 'applySurface')
    assert.deepEqual(requests[1].updated, ['name'])
    assert.deepEqual(requests[1].old, { name: 'Parent' })
    assert.deepEqual(requests[1].arguments.mount, { source: 'custom' })
    assert.equal(requests[1].arguments.request.component, 'editor')
    assert.equal(requests[1].arguments.request.method, 'submit')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect.poll(() => requests.length).toBe(3)
    assert.equal(requests[2].method, 'submit')
    assert.deepEqual(requests[2].state, { name: 'Applied own draft' })
    assert.deepEqual(requests[2].updated, [])
    const launcher = page.getByRole('button', {
        name: 'Open custom surface',
        exact: true,
    })
    await launcher.click()
    await expect(dialog).toHaveAccessibleName('Serialized owner')
    await expect(dialog.getByRole('textbox')).toHaveValue('Fresh serialized')
    assert.equal(requests.length, 3)
    await dialog.getByRole('textbox').fill('Retained accepted draft')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog).toHaveAccessibleName('Same-key owner')
    await expect(dialog.getByRole('textbox')).toHaveValue(
        'Retained accepted draft',
    )
    await expect(dialog.getByRole('textbox')).toBeEnabled()
    await dialog.getByRole('textbox').fill('Before replacement')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(parent).toHaveValue('Before replacement')
    await launcher.click()
    await expect(dialog).toHaveAccessibleName('Replacement owner')
    await expect(dialog.getByRole('textbox')).toHaveValue(
        'Replacement serialized',
    )
    assert.equal(requests.length, 5)
    await dialog.getByRole('textbox').fill('Before removal')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        0,
    )
    await expect(parent).toHaveValue('Before removal')
    assert.equal(requests.length, 6)
    assert.equal(requests[4].arguments.key, 'modal')
    assert.equal(requests[5].arguments.key, 'replacement')
    assert.equal(
        requests.filter(({ method }) => method === 'prepareSurface').length,
        1,
    )
})

for (const formFree of [false, true]) {
    test(`nested live updates and draft actions tunnel as isolated writes${formFree ? ' through form-free surface content' : ''} without flushing ancestor hooks`, async (context) => {
        const requests = []
        const chainFor = (request) => {
            const chain = [request]
            while (chain.at(-1).arguments?.request)
                chain.push(chain.at(-1).arguments.request)
            return chain
        }
        const nested = modalButton(
            formFree ? 'middle.nested' : 'editor.nested',
            {
                label: 'Nested',
            },
        )
        const middle = modalButton('editor.middle', { label: 'Middle' })
        middle.surfaces.modal.applyForm = null
        const outerSchema = [surfaceField(), formFree ? middle : nested]
        const liveField = surfaceField()
        liveField.props.live = { onBlur: true, debounce: null }
        const note = surfaceField()
        note.key = 'editor.note'
        note.props.name = 'note'
        note.props.label = 'Draft note'
        const innerSchema = [
            liveField,
            note,
            {
                type: 'button',
                key: 'editor.change',
                props: {
                    label: 'Change inner draft',
                    action: { method: 'change', writing: true },
                },
            },
        ]
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                const chain = chainFor(request)
                const leaf = chain.at(-1)
                if (request.method === 'applySurface') {
                    return route.fulfill({
                        json: {
                            result: {
                                result: null,
                                submitted: {
                                    state: leaf.state,
                                    schema: outerSchema,
                                },
                                completion: { close: true },
                            },
                        },
                    })
                }
                let response
                if (leaf.method === 'prepareSurface') {
                    const content =
                        leaf.component === 'settings.edit'
                            ? surfaceContent({ name: 'Outer' }, outerSchema)
                            : leaf.component === 'editor.middle'
                              ? {
                                    schema: [
                                        nested,
                                        {
                                            ...surfaceContent().schema[1],
                                            schema: [
                                                surfaceContent().schema[1]
                                                    .schema[1],
                                            ],
                                        },
                                    ],
                                }
                              : surfaceContent(
                                    { name: 'Inner', note: 'Note' },
                                    innerSchema,
                                )
                    response = { result: content }
                } else {
                    response = {
                        result: null,
                        state:
                            leaf.method === 'afterStateUpdated'
                                ? { name: 'Live normalized' }
                                : { note: 'Action normalized' },
                    }
                }
                for (let index = 1; index < chain.length; index++)
                    response = { result: response }
                return route.fulfill({ json: response })
            },
            {
                state: { name: 'Parent' },
                component: {
                    type: 'section',
                    props: {},
                    schema: [
                        surfaceField('settings'),
                        modalButton('settings.edit'),
                    ],
                },
            },
        )
        await page.getByRole('textbox').fill('Pending parent')
        await page.getByRole('button', { name: 'Edit', exact: true }).click()
        const outer = page.getByRole('dialog', { name: 'Edit', exact: true })
        await outer.getByRole('textbox').fill('Pending outer')
        if (formFree)
            await outer
                .getByRole('button', { name: 'Middle', exact: true })
                .click()
        await page.getByRole('button', { name: 'Nested', exact: true }).click()
        const inner = page.getByRole('dialog', { name: 'Nested', exact: true })
        const name = inner.getByRole('textbox', {
            name: 'Member name',
            exact: true,
        })
        await expect(name).toHaveValue('Inner')
        const beforeWrites = requests.length
        await name.fill('Pending live')
        await name.press('Tab')
        await expect(name).toHaveValue('Live normalized')
        await inner
            .getByRole('textbox', { name: 'Draft note', exact: true })
            .fill('Pending note')
        await inner
            .getByRole('button', { name: 'Change inner draft', exact: true })
            .click()
        await expect(
            inner.getByRole('textbox', { name: 'Draft note', exact: true }),
        ).toHaveValue('Action normalized')
        assert.equal(requests.length, beforeWrites + 2)
        for (const [index, method] of [
            'afterStateUpdated',
            'change',
        ].entries()) {
            const chain = chainFor(requests[beforeWrites + index])
            const leaf = chain.at(-1)
            assert.equal(chain.length, formFree ? 4 : 3)
            for (const wrapper of chain.slice(0, -1)) {
                assert.equal(wrapper.method, 'surface')
                assert.equal(wrapper.updated, undefined)
                assert.equal(wrapper.old, undefined)
            }
            assert.deepEqual(chain[0].state, { name: 'Pending parent' })
            assert.deepEqual(chain[1].state, { name: 'Pending outer' })
            if (formFree) assert.deepEqual(chain[2].state, {})
            assert.equal(leaf.method, method)
            assert.deepEqual(leaf.updated, [index === 0 ? 'name' : 'note'])
        }
        await inner.getByRole('button', { name: 'Cancel', exact: true }).click()
        if (formFree)
            await page
                .getByRole('dialog', { name: 'Middle', exact: true })
                .getByRole('button', { name: 'Cancel', exact: true })
                .click()
        await expect(outer.getByRole('textbox')).toHaveValue('Pending outer')
        await outer.getByRole('button', { name: 'Apply', exact: true }).click()
        await expect(page.getByRole('dialog')).toHaveCount(0)
        const application = requests.at(-1)
        assert.equal(application.method, 'applySurface')
        assert.deepEqual(application.updated, ['name'])
        assert.deepEqual(application.old, { name: 'Parent' })
        assert.deepEqual(application.arguments.request.updated, ['name'])
        assert.deepEqual(application.arguments.request.old, { name: 'Outer' })
        assert.deepEqual(application.arguments.request.state, {
            name: 'Pending outer',
        })
    })
}

test('debounced live surface typing stays enabled and focused and preserves keystrokes across a deferred response without changing the parent', async (context) => {
    const first = Promise.withResolvers()
    context.after(() => first.resolve())
    const requests = []
    let writes = 0
    const field = surfaceField()
    field.props.live = { debounce: 150 }
    const parentField = surfaceField('settings')
    parentField.props.label = 'Parent name'
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: { result: surfaceContent({ name: '' }, [field]) },
                })
            }
            if (request.method === 'surface') {
                if (++writes === 1) {
                    await first.promise
                    return route.fulfill({
                        json: {
                            result: {
                                result: null,
                                state: { name: 'Server version' },
                            },
                        },
                    })
                }
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            schema: [
                                field,
                                {
                                    type: 'text',
                                    props: { content: 'Draft synchronized' },
                                },
                            ],
                        },
                    },
                })
            }
            return route.fulfill({ json: { result: null } })
        },
        {
            state: { name: 'Parent' },
            component: {
                type: 'section',
                props: {},
                schema: [parentField, modalButton('settings.edit')],
            },
        },
    )
    const parent = page.getByRole('textbox', {
        name: 'Parent name',
        exact: true,
    })
    await parent.fill('Pending parent')
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const input = dialog.getByRole('textbox')
    await input.pressSequentially('Ada')
    await expect.poll(() => requests.length).toBe(2)
    assert.equal(requests[1].method, 'surface')
    assert.equal(requests[1].arguments.request.method, 'afterStateUpdated')
    assert.deepEqual(requests[1].arguments.request.state, { name: 'Ada' })
    await expect(input).toBeEditable()
    await expect(input).toBeFocused()
    await input.pressSequentially(' Lovelace')
    await expect(input).toHaveValue('Ada Lovelace')
    first.resolve()
    await expect.poll(() => requests.length).toBe(3)
    await expect(
        dialog.getByText('Draft synchronized', { exact: true }),
    ).toBeVisible()
    await expect(input).toBeEditable()
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('Ada Lovelace')
    assert.deepEqual(requests[2].arguments.request.state, {
        name: 'Ada Lovelace',
    })
    for (const request of requests.slice(1)) {
        assert.equal(request.updated, undefined)
        assert.deepEqual(request.state, { name: 'Pending parent' })
    }
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(parent).toHaveValue('Pending parent')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect.poll(() => requests.length).toBe(4)
    assert.equal(requests[3].method, 'submit')
    assert.deepEqual(requests[3].updated, ['name'])
    assert.deepEqual(requests[3].old, { name: 'Parent' })
    assert.deepEqual(requests[3].state, { name: 'Pending parent' })
})

for (const queued of [false, true]) {
    test(`ancestor dismissal waits for descendant ${queued ? 'queued and running writes' : 'running write'} to settle`, async (context) => {
        const first = Promise.withResolvers()
        const second = Promise.withResolvers()
        context.after(() => {
            first.resolve()
            second.resolve()
        })
        const requests = []
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'prepareSurface') {
                    return route.fulfill({
                        json: {
                            result: surfaceContent({ name: 'Outer draft' }, [
                                surfaceField(),
                                modalButton('editor.nested', {
                                    label: 'Nested',
                                }),
                            ]),
                        },
                    })
                }
                const inner = request.arguments.request
                if (inner.method === 'prepareSurface') {
                    return route.fulfill({
                        json: {
                            result: {
                                result: surfaceContent(
                                    { name: 'Inner draft' },
                                    [
                                        surfaceField(),
                                        {
                                            type: 'surface-writer',
                                            key: 'editor.writer',
                                            props: { queued },
                                        },
                                    ],
                                ),
                            },
                        },
                    })
                }
                const writing = inner.arguments.request
                await (writing.method === 'first'
                    ? first.promise
                    : second.promise)
                return route.fulfill({
                    json: { result: { result: { result: null } } },
                })
            },
            {
                state: { name: 'Parent' },
                component: modalButton('settings.edit'),
            },
        )
        await page.getByRole('button', { name: 'Edit', exact: true }).click()
        const outer = page.getByRole('dialog', { name: 'Edit', exact: true })
        await outer.getByRole('textbox').fill('Pending outer')
        await outer.getByRole('button', { name: 'Nested', exact: true }).click()
        const nested = page.getByRole('dialog', { name: 'Nested', exact: true })
        await nested.getByRole('textbox').fill('Pending inner')
        await nested
            .getByRole('button', { name: 'Write descendant', exact: true })
            .click()
        await expect.poll(() => requests.length).toBe(3)
        await expect(
            outer.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeEnabled()
        await expect(
            nested.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeEnabled()
        await expect(outer.getByRole('textbox')).toBeEditable()
        await expect(nested.getByRole('textbox')).toBeEditable()
        await nested
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(outer).toBeVisible()
        await expect(nested).toBeVisible()
        await page.keyboard.press('Escape')
        await page.keyboard.press('Escape')
        await expect(outer).toBeVisible()
        await expect(nested).toBeVisible()
        assert.equal(requests[2].method, 'surface')
        assert.equal(requests[2].updated, undefined)
        assert.equal(requests[2].arguments.request.method, 'surface')
        assert.equal(requests[2].arguments.request.updated, undefined)
        assert.deepEqual(requests[2].arguments.request.state, {
            name: 'Pending outer',
        })
        assert.deepEqual(
            requests[2].arguments.request.arguments.request.updated,
            ['name'],
        )
        first.resolve()
        if (queued) {
            await expect.poll(() => requests.length).toBe(4)
            await expect(
                outer.getByRole('button', { name: 'Cancel', exact: true }),
            ).toBeEnabled()
            await expect(
                nested.getByRole('button', { name: 'Cancel', exact: true }),
            ).toBeEnabled()
            await expect(nested.getByRole('textbox')).toBeEditable()
            await nested
                .getByRole('button', { name: 'Cancel', exact: true })
                .click()
            await expect(nested).toBeVisible()
            await page.keyboard.press('Escape')
            await expect(outer).toBeVisible()
            await expect(nested).toBeVisible()
            assert.equal(
                requests[3].arguments.request.arguments.request.method,
                'second',
            )
            assert.deepEqual(
                requests[3].arguments.request.arguments.request.updated,
                [],
            )
            second.resolve()
        }
        await expect(
            nested.getByRole('status', { name: 'Descendant write status' }),
        ).toHaveText('Finished')
        await expect(
            nested.getByRole('button', { name: 'Cancel', exact: true }),
        ).toBeEnabled()
        await nested
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(nested).toHaveCount(0)
        await expect(outer.getByRole('textbox')).toHaveValue('Pending outer')
        await outer.getByRole('button', { name: 'Cancel', exact: true }).click()
        await expect(page.getByRole('dialog')).toHaveCount(0)
        assert.equal(requests.length, queued ? 4 : 3)
    })
}

for (const confirm of [false, true]) {
    test(`a same-key surface refresh preserves the mounted draft and updates the Apply target (confirmation: ${confirm})`, async (context) => {
        const requests = []
        let release
        const updating = new Promise((resolve) => (release = resolve))
        context.after(() => release())
        const field = {
            type: 'text-input',
            key: 'settings.layout',
            props: {
                name: 'layout',
                label: 'Layout',
                type: 'text',
                required: false,
                disabled: false,
                helperText: null,
                live: { onBlur: true, debounce: null },
            },
        }
        const editor = modalButton('settings.edit')
        editor.surfaces.modal.expressions = {
            slideOver: { eq: [{ state: 'layout' }, { value: 'slideover' }] },
        }
        const initialEditor = structuredClone(editor)
        initialEditor.surfaces.modal.applyForm = null
        const page = await renderRepeater(
            context,
            async (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                if (request.method === 'prepareSurface') {
                    const content = surfaceContent({ title: 'Initial title' }, [
                        {
                            ...field,
                            key: 'editor.title',
                            props: {
                                ...field.props,
                                name: 'title',
                                label: 'Title',
                                live: null,
                            },
                        },
                    ])
                    if (confirm)
                        content.schema[1].schema[0] = confirmedButton(
                            'footer.submit',
                            { label: 'Apply', submit: true },
                            {
                                props: {
                                    heading: 'Apply changes?',
                                    submitActionLabel: 'Proceed',
                                    cancelActionLabel: 'Back',
                                },
                            },
                        )
                    return route.fulfill({ json: { result: content } })
                }
                if (request.method !== 'afterStateUpdated') {
                    return route.fulfill({
                        json: {
                            result: {
                                result: null,
                                errors: { title: 'Title unavailable.' },
                            },
                        },
                    })
                }
                await updating
                return route.fulfill({
                    json: {
                        result: null,
                        state: { layout: 'slideover' },
                        nodes: { 'settings.edit': editor },
                    },
                })
            },
            {
                state: { layout: 'modal' },
                component: {
                    type: 'section',
                    props: { heading: 'Editor' },
                    schema: [field, initialEditor],
                },
            },
        )
        await page
            .getByRole('textbox', { name: 'Layout', exact: true })
            .fill('Pending change')
        await page.getByRole('button', { name: 'Edit', exact: true }).click()
        const dialog = page.getByRole('dialog', { name: 'Edit', exact: true })
        const title = dialog.getByRole('textbox', {
            name: 'Title',
            exact: true,
        })
        await expect(title).toHaveValue('Initial title')
        assert((await dialog.boundingBox()).height < page.viewportSize().height)
        await title.fill('Kept draft')
        await expect
            .poll(() =>
                requests.some(
                    ({ component, method }) =>
                        component === 'settings' &&
                        method === 'afterStateUpdated',
                ),
            )
            .toBe(true)
        const apply = dialog.getByRole('button', { name: 'Apply', exact: true })
        const proceed = page.getByRole('button', { name: 'Proceed' })
        if (confirm) {
            await apply.click()
            await expect(proceed).toBeVisible()
        }
        release()
        await expect(
            page.getByRole('dialog', { includeHidden: true }),
        ).toHaveCSS('height', `${page.viewportSize().height}px`)
        if (confirm) {
            await proceed.click()
            await expect(
                page
                    .getByRole('listitem')
                    .filter({ hasText: 'This action changed' }),
            ).toBeVisible()
            await page.getByRole('button', { name: 'Back' }).click()
            await expect(
                page.getByRole('alertdialog', { includeHidden: true }),
            ).toHaveCount(0)
            await expect(apply).toBeFocused()
        } else await expect(title).toBeFocused()
        await expect(title).toHaveValue('Kept draft')
        assert.equal(requests.length, 2)
        if (confirm) {
            await title.press('Enter')
            await expect(proceed).toBeVisible()
            assert.equal(requests.length, 2)
            await proceed.click()
        } else await apply.click()
        await expect(title).toHaveAccessibleDescription('Title unavailable.')
        assert.equal(requests.length, 3)
        assert.equal(requests[2].method, 'applySurface')
        assert.equal(requests[2].arguments.request.state.title, 'Kept draft')
        await dialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        await expect(
            page.getByRole('textbox', { name: 'Layout', exact: true }),
        ).toHaveValue('slideover')
    })
}

test('three local editors reuse form keys while Escape dismisses only the active popup and backdrop dismissal protects dirty state', async (context) => {
    function editor(depth) {
        const button = modalButton(
            depth === 1 ? 'settings.edit' : 'editor.edit',
            { label: `Level ${depth}` },
        )
        button.surfaces.modal.props.autofocus = false
        button.surfaces.modal.unsavedChangesAlert = true
        button.surfaces.modal.content = surfaceContent(
            { name: `Draft ${depth}`, role: 'member' },
            [
                surfaceField(),
                depth < 3
                    ? editor(depth + 1)
                    : {
                          type: 'select',
                          key: 'editor.role',
                          props: {
                              name: 'role',
                              native: false,
                              label: 'Role',
                              options: [
                                  { value: 'member', label: 'Member' },
                                  { value: 'lead', label: 'Lead' },
                              ],
                          },
                      },
            ],
        )
        return button
    }
    const page = await renderRepeater(
        context,
        () => assert.fail('Local edits should not make a request'),
        { component: editor(1) },
    )
    await addTheme(page)
    const trigger = (depth) =>
        page.getByRole('button', { name: `Level ${depth}` })
    const dialog = (depth) =>
        page.getByRole('dialog', { name: `Level ${depth}` })
    for (const depth of [1, 2, 3]) {
        await trigger(depth).click()
        await expect(dialog(depth)).toBeFocused()
        await expect(dialog(depth).getByRole('textbox')).toHaveValue(
            `Draft ${depth}`,
        )
    }
    const role = dialog(3).getByRole('combobox')
    await role.click()
    await expect(page.getByRole('option', { name: 'Lead' })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(role).toBeFocused()
    await expect(page.getByRole('listbox')).toBeHidden()
    await dialog(3).getByRole('textbox').fill('Changed')
    await page.mouse.click(4, 4)
    const discard = page.getByRole('alertdialog')
    await expect(
        discard.getByRole('button', { name: 'Keep editing' }),
    ).toBeFocused()
    await assertAccessible(page)
    await page.keyboard.press('Escape')
    await expect(discard).toBeHidden()
    await expect(dialog(3).getByRole('textbox')).toHaveValue('Changed')
    await page.mouse.click(4, 4)
    await discard.getByRole('button', { name: 'Discard changes' }).click()
    await expect(discard).toBeHidden()
    for (const depth of [2, 1]) {
        await expect(dialog(depth + 1)).toBeHidden()
        await expect(trigger(depth + 1)).toBeFocused()
        await expect(dialog(depth).getByRole('textbox')).toHaveValue(
            `Draft ${depth}`,
        )
        await page.keyboard.press('Escape')
    }
    await expect(dialog(1)).toBeHidden()
    await expect(trigger(1)).toBeFocused()
})

test('a lazy surface in Strict Mode targets each footer submission and protects the other dirty draft', async (context) => {
    const editor = modalButton('settings.edit')
    editor.props.successRedirectUrl = '#published'
    editor.surfaces.modal.unsavedChangesAlert = true
    const content = surfaceContent({ name: 'Ada' }, [surfaceField()])
    content.schema.splice(1, 0, {
        type: 'form',
        key: 'second',
        props: { state: { name: 'Grace' }, submitActionLabel: null },
        schema: [surfaceField('second')],
    })
    content.schema.at(-1).schema.push({
        type: 'button',
        key: 'footer.saveSecond',
        props: { label: 'Save second', submit: 'second' },
    })
    const submissions = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'prepareSurface')
                return route.fulfill({ json: { result: content } })
            const { component, state } = request.arguments.request
            submissions.push([request.method, component, state.name])
            if (component === 'second') {
                if (state.name === 'Grace Hopper') return route.abort()
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            submitted: {
                                state: { name: 'Grace Hopper' },
                                schema: [surfaceField('second')],
                            },
                            completion: { close: false },
                        },
                    },
                })
            }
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
        { component: editor, strict: true },
    )
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const inputs = dialog.getByRole('textbox')
    await expect(inputs).toHaveCount(2)
    await inputs.first().fill('Saved')
    await inputs.last().fill('Unsaved')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    const discard = page.getByRole('alertdialog')
    await expect(discard).toBeVisible()
    await expect(page).toHaveURL(/#published$/)
    await page.evaluate(() => history.replaceState(null, '', '/'))
    await discard.getByRole('button', { name: 'Keep editing' }).click()
    await expect(inputs.last()).toHaveValue('Unsaved')
    await dialog.getByRole('button', { name: 'Save second' }).click()
    await expect(inputs.last()).toHaveValue('Grace Hopper')
    await expect(inputs.first()).toHaveValue('Saved')
    assert.equal(new URL(page.url()).hash, '')
    assert.deepEqual(submissions, [
        ['applySurface', 'editor', 'Saved'],
        ['surface', 'second', 'Unsaved'],
    ])
    const second = dialog.getByRole('button', { name: 'Save second' })
    await second.click()
    await expect(dialog.getByText(/couldn't confirm/)).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    const edit = page.getByRole('button', { name: 'Edit', exact: true })
    await expect(edit).toBeEnabled()
    await edit.click()
    await expect(second).toBeDisabled()
    await expect(dialog.getByRole('button', { name: 'Apply' })).toBeEnabled()
})

test('serialized editors copy opening values once, start clean and reopen with isolated fresh drafts without preparation', async (context) => {
    const requests = []
    const editor = modalButton('settings.edit')
    const prepared = surfaceContent({ name: 'Baseline' }, [surfaceField()])
    prepared.fill = { editor: { name: { state: 'name' } } }
    editor.surfaces.modal.content = prepared
    editor.surfaces.modal.unsavedChangesAlert = true
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const state = request.arguments.request.state
            return route.fulfill({
                json: {
                    result: {
                        result: null,
                        submitted: { state, schema: [surfaceField()] },
                        completion: { close: true },
                    },
                    state,
                },
            })
        },
        {
            component: {
                type: 'section',
                props: {},
                schema: [surfaceField('settings'), editor],
            },
            state: { name: 'Parent' },
        },
    )
    const trigger = page.getByRole('button', { name: 'Edit', exact: true })
    const owner = page.getByRole('textbox')
    await owner.fill('Unsaved owner')
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('textbox')).toHaveValue('Unsaved owner')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await owner.fill('Next owner')
    await trigger.click()
    await expect(dialog.getByRole('textbox')).toHaveValue('Next owner')
    await dialog.getByRole('textbox').fill('Discard me')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Discard changes', exact: true })
        .click()
    await expect(dialog).toHaveCount(0)
    await expect(owner).toHaveValue('Next owner')
    await trigger.click()
    await expect(dialog.getByRole('textbox')).toHaveValue('Next owner')
    assert.equal(requests.length, 0)
    await dialog.getByRole('textbox').fill('Applied')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(owner).toHaveValue('Applied')
    assert.equal(requests.length, 1)
    assert.equal(requests[0].method, 'applySurface')
})

test('opening overlays reconcile dependent built-in and custom representations without converting explicit browser values twice', async (context) => {
    const editor = modalButton('edit')
    const mode = {
        ...surfaceField(),
        key: 'editor.mode',
        props: { ...surfaceField().props, name: 'mode', label: 'Mode' },
    }
    const amount = {
        ...surfaceField(),
        key: 'editor.amount',
        props: {
            ...surfaceField().props,
            name: 'amount',
            label: 'Amount',
            type: 'numeric',
        },
        expressions: { type: { state: 'mode' } },
    }
    const custom = (name) => ({
        type: 'representation-field',
        key: `editor.${name}`,
        props: { name, mode: 'numeric' },
        expressions: { mode: { state: 'mode' } },
    })
    editor.surfaces.modal.unsavedChangesAlert = true
    editor.surfaces.modal.content = {
        ...surfaceContent(
            { mode: 'numeric', amount: 12, automatic: 5, explicit: 9 },
            [mode, amount, custom('automatic'), custom('explicit')],
        ),
        fill: {
            editor: { mode: { value: 'text' }, explicit: { value: 'text:9' } },
        },
    }
    const page = await renderRepeater(
        context,
        () => assert.fail('Opening must not request preparation'),
        { component: editor, inForm: false },
    )
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(
        dialog.getByRole('textbox', { name: 'Amount', exact: true }),
    ).toHaveValue('12')
    await expect(
        dialog.getByRole('status', { name: 'automatic', exact: true }),
    ).toHaveText('"text:5"')
    await expect(
        dialog.getByRole('status', { name: 'explicit', exact: true }),
    ).toHaveText('"text:9"')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
})

for (const protection of ['hidden', 'disabled']) {
    test(`opening bindings reject destinations made ${protection} by the overlay`, async (context) => {
        const editor = modalButton('settings.edit')
        const name = surfaceField()
        const locked = { eq: [{ state: 'mode' }, { value: 'locked' }] }
        if (protection === 'hidden') name.hiddenWhen = locked
        else name.expressions = { disabled: locked }
        const mode = {
            ...surfaceField(),
            key: 'editor.mode',
            props: { ...surfaceField().props, name: 'mode' },
        }
        editor.surfaces.modal.content = {
            ...surfaceContent({ name: 'Baseline', mode: 'editable' }, [
                name,
                mode,
            ]),
            fill: {
                editor: { mode: { state: 'name' }, name: { value: 'Bound' } },
            },
        }
        const page = await renderRepeater(
            context,
            () => assert.fail('Invalid opening must not request preparation'),
            {
                state: { name: 'locked' },
                component: {
                    type: 'section',
                    props: {},
                    schema: [surfaceField('settings'), editor],
                },
            },
        )
        const trigger = page.getByRole('button', { name: 'Edit', exact: true })
        await trigger.click()
        await expect(
            page.getByRole('alert').filter({ hasText: 'must remain editable' }),
        ).toHaveCount(1)
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await page.getByRole('textbox').fill('editable')
        await trigger.click()
        await expect(
            page.getByRole('dialog').getByRole('textbox').first(),
        ).toHaveValue('Bound')
    })
}

test('lazy retries retain the opening snapshot while a pending owner update changes its draft', async (context) => {
    const updating = Promise.withResolvers()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    let preparations = 0
    const parentField = surfaceField('settings')
    parentField.props.live = { onBlur: false, debounce: 0 }
    const editor = modalButton('settings.edit')
    const page = await renderRepeater(
        context,
        async (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'afterStateUpdated') {
                updating.resolve()
                await release.promise
                return route.fulfill({
                    json: {
                        result: null,
                        state: { name: 'Server normalized' },
                        schema: [
                            {
                                type: 'section',
                                props: {},
                                schema: [parentField, editor],
                            },
                        ],
                    },
                })
            }
            assert.equal(request.method, 'prepareSurface')
            preparations++
            if (preparations === 1) {
                await release.promise
                return route.fulfill({ status: 503, json: {} })
            }
            return route.fulfill({
                json: {
                    result: {
                        ...surfaceContent({ name: 'Stale prepared baseline' }, [
                            surfaceField(),
                        ]),
                        fill: { editor: { name: { state: 'name' } } },
                    },
                },
            })
        },
        {
            state: { name: 'Parent' },
            component: {
                type: 'section',
                props: {},
                schema: [parentField, editor],
            },
        },
    )
    const parent = page.getByRole('textbox')
    await parent.fill('Opening snapshot')
    await updating.promise
    const trigger = page.getByRole('button', { name: 'Edit', exact: true })
    await trigger.click()
    await expect.poll(() => preparations).toBe(1)
    release.resolve()
    const dialog = page.getByRole('dialog')
    await expect(parent).toHaveValue('Server normalized')
    await dialog.getByRole('button', { name: 'Try again', exact: true }).click()
    await expect(dialog.getByRole('textbox')).toHaveValue('Opening snapshot')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await trigger.click()
    await expect(dialog.getByRole('textbox')).toHaveValue('Server normalized')
    assert.equal(preparations, 3)
})

async function holdDialogExit(page) {
    const style = await page.addStyleTag({
        content:
            '@keyframes surface-exit { from { opacity: 1 } to { opacity: 0 } } [role="dialog"][data-ending-style] { animation: surface-exit 30s linear paused }',
    })

    return () => style.evaluate((element) => element.remove())
}

test('a surface can reopen during its exit without old disposal or focus stealing from the replacement', async (context) => {
    const editor = modalButton('edit')
    editor.surfaces.modal.content = surfaceContent({ name: 'Fresh' }, [
        surfaceField(),
    ])
    const page = await renderRepeater(
        context,
        () => assert.fail('Opening must not request preparation'),
        { component: editor, inForm: false },
    )
    const releaseExit = await holdDialogExit(page)
    const trigger = page.getByRole('button', { name: 'Edit', exact: true })
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox').fill('Old draft')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await trigger.evaluate((button) => button.click())
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        2,
    )
    const replacement = dialog.last()
    await expect(replacement.getByRole('textbox')).toHaveValue('Fresh')
    await replacement.getByRole('textbox').fill('Replacement draft')
    await releaseExit()
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        1,
    )
    await expect(replacement.getByRole('textbox')).toBeFocused()
    await expect(replacement.getByRole('textbox')).toHaveValue(
        'Replacement draft',
    )
    await replacement
        .getByRole('button', { name: 'Cancel', exact: true })
        .click()
    await expect(page.getByRole('dialog', { includeHidden: true })).toHaveCount(
        0,
    )
    await expect(trigger).toBeFocused()
})

for (const next of ['Rename', 'Duplicate']) {
    test(`opening ${next} during Rename's exit invalidates its pending parent cancellation`, async (context) => {
        const child = modalButton('editor.child', { label: 'Rename' })
        child.props.cancelParentActionsOnClose = true
        child.surfaces.modal.content = surfaceContent({ name: 'Initial' }, [
            surfaceField(),
        ])
        const sibling = modalButton('editor.duplicate', { label: 'Duplicate' })
        sibling.surfaces.modal.content = child.surfaces.modal.content
        const editor = modalButton('edit')
        editor.surfaces.modal.content = surfaceContent({}, [child, sibling])
        const page = await renderRepeater(
            context,
            () => assert.fail('Unexpected request'),
            { component: editor, inForm: false },
        )
        const releaseExit = await holdDialogExit(page)
        await page.getByRole('button', { name: 'Edit' }).click()
        const trigger = page.getByRole('button', {
            name: 'Rename',
            includeHidden: true,
        })
        await trigger.click()
        await page
            .getByRole('dialog', { name: 'Rename' })
            .getByRole('button', { name: 'Cancel' })
            .click()
        await page
            .getByRole('button', { name: next, includeHidden: true })
            .evaluate((button) => button.click())
        const dialogs = page.getByRole('dialog', { includeHidden: true })
        await expect(dialogs).toHaveCount(3)
        const replacement = dialogs.last().getByRole('textbox')
        await replacement.fill('Replacement draft')
        await releaseExit()
        await expect(dialogs).toHaveCount(2)
        await expect(replacement).toBeFocused()
        await expect(replacement).toHaveValue('Replacement draft')
    })
}

test('prepared surfaces show recoverable errors and ignore cancelled preparation', async (context) => {
    let attempts = 0
    let release
    const delayed = new Promise((resolve) => (release = resolve))
    context.after(() => release())
    const component = modalButton('edit', { label: 'Edit member' })
    component.surfaces.modal.props.slideOver = true
    const page = await renderRepeater(
        context,
        async (route) => {
            attempts++
            if (attempts === 1) return route.fulfill({ status: 403, json: {} })
            const attempt = attempts
            if (attempt === 2) await delayed
            await route
                .fulfill({
                    json: {
                        result: {
                            schema: [
                                {
                                    type: 'text',
                                    props: {
                                        content:
                                            attempt === 2
                                                ? 'Stale preparation'
                                                : 'Current preparation',
                                    },
                                },
                                surfaceContent().schema[1],
                            ],
                        },
                    },
                })
                .catch(() => {})
        },
        { component, inForm: false },
    )
    const trigger = page.getByRole('button', {
        name: 'Edit member',
        exact: true,
    })
    const dialog = page.getByRole('dialog')
    await trigger.click()
    await expect(dialog.getByRole('alert')).toContainText("aren't allowed")
    await dialog.getByRole('button', { name: 'Try again', exact: true }).click()
    await expect(dialog.getByRole('status')).toHaveText('Loading…')
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await trigger.click()
    await expect(dialog).toContainText('Current preparation')
    release()
    await expect(dialog).not.toContainText('Stale preparation')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    assert.equal(attempts, 3)
})

test('opening a sibling editor refreshes changed repeater structures after partial add and delete renders', async (context) => {
    const requests = []
    const initial = { members: ['ada'], 'members.ada.name': 'Ada' }
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent(request.state, [
                            repeater(request.state.members, {
                                root: 'editor',
                            }),
                        ]),
                    },
                })
            }
            const members = request.method === 'add' ? ['ada', 'new'] : ['new']
            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        members,
                        ...(request.method === 'add'
                            ? { 'members.new.name': 'New member' }
                            : {}),
                    },
                    nodes: { 'settings.members': repeater(members) },
                },
            })
        },
        {
            state: initial,
            component: {
                type: 'section',
                props: { heading: 'Members' },
                schema: [
                    repeater(initial.members),
                    modalButton('settings.edit'),
                ],
            },
        },
    )
    await page.getByRole('button', { name: 'Add member', exact: true }).click()
    await expect(page.getByRole('textbox')).toHaveCount(2)
    await page.getByRole('textbox').nth(1).fill('Unsaved new member')
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('textbox')).toHaveCount(2)
    await expect(dialog.getByRole('textbox').nth(1)).toHaveValue(
        'Unsaved new member',
    )
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await page
        .getByRole('button', { name: 'Delete item 1 of members', exact: true })
        .click()
    await expect(page.getByRole('textbox')).toHaveCount(1)
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    await expect(dialog.getByRole('textbox')).toHaveCount(1)
    await expect(dialog.getByRole('textbox')).toHaveValue('Unsaved new member')
    assert.deepEqual(
        requests.map(({ method }) => method),
        ['add', 'prepareSurface', 'delete', 'prepareSurface'],
    )
    assert.equal(requests[1].updated, undefined)
})

test('nested preparation tunnels as a read and leaves unsent parent edits pending until Apply', async (context) => {
    const requests = []
    const name = repeater(['ada']).schema[0].schema[0]
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent({}, [
                            modalButton('editor.nested', {
                                label: 'Nested',
                            }),
                        ]),
                    },
                })
            }
            if (request.method === 'readSurface') {
                return route.fulfill({
                    json: {
                        result: {
                            result: surfaceContent(),
                        },
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: {
                        result: null,
                        submitted: {
                            state: {},
                            schema: surfaceContent().schema[0].schema,
                        },
                        completion: { close: true },
                    },
                },
            })
        },
        {
            state: { members: ['ada'], 'members.ada.name': 'Ada' },
            component: {
                type: 'section',
                props: {},
                schema: [name, modalButton('settings.edit')],
            },
        },
    )
    await page.getByRole('textbox').fill('Unsaved parent')
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    await page.getByRole('button', { name: 'Nested', exact: true }).click()
    const nested = page.getByRole('dialog', { name: 'Nested', exact: true })
    await expect(
        nested.getByRole('button', { name: 'Apply', exact: true }),
    ).toBeVisible()
    assert.equal(requests.length, 2)
    assert.equal(requests[0].method, 'prepareSurface')
    assert.equal(requests[0].updated, undefined)
    assert.equal(requests[1].method, 'readSurface')
    assert.equal(requests[1].updated, undefined)
    assert.equal(requests[1].arguments.request.method, 'prepareSurface')
    await nested.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(nested).toHaveCount(0)
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Apply', exact: true })
        .click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    assert.equal(requests[2].method, 'applySurface')
    assert.deepEqual(requests[2].updated, ['members.ada.name'])
})
