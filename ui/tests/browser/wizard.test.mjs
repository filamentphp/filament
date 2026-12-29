import { test } from 'node:test'
import { expect } from 'playwright/test'

import { assertAccessible } from './fixtures/accessibility.mjs'
import {
    defaultFooter,
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
} from './fixtures/repeater.mjs'
import { schemaPage } from './schema-page.mjs'

function wizard(root, props = {}, prefix = '') {
    const key = `${root}.setup`
    const step = (label, field) => ({
        type: 'wizard-step',
        key: `${key}.${field}`,
        props: { label },
        schema: [
            {
                type: 'text-input',
                key: `${key}.${field}.input`,
                props: {
                    name: prefix + field,
                    label: `Project ${field}`,
                    type: 'text',
                    live: null,
                },
            },
        ],
    })
    const slot = (name, label, button) => ({
        type: 'slot',
        key: `${key}.${name}Action`,
        props: { slot: `${name}Action` },
        schema: [
            {
                type: 'button',
                key: `${key}.${name}Action.${name}`,
                props: { label, ...button },
            },
        ],
    })
    return {
        type: 'wizard',
        key,
        props,
        schema: [
            slot('previous', 'Back'),
            slot('next', 'Continue', {
                action: { method: 'action', writing: true },
            }),
            step('Details', 'name'),
            step('Access', 'owner'),
        ],
    }
}

test('an RTL wizard announces localized step statuses and preserves application labels', async (context) => {
    const form = {
        type: 'form',
        key: 'order',
        props: { state: { name: '', owner: '' } },
        schema: [wizard('order', { skippable: true })],
    }
    const page = await schemaPage(context, [
        {
            type: 'embedded',
            key: 'arabic',
            props: {
                url: '/',
                nodes: [form],
                localization: {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-schemas::components.wizard.header.step.statuses.completed':
                            'تمت',
                        'filament-schemas::components.wizard.header.step.statuses.upcoming':
                            'قادمة',
                    },
                },
            },
        },
    ])
    const details = page.getByRole('button', { name: /Details/ })
    const access = page.getByRole('button', { name: /Access/ })
    await expect(access).toHaveAccessibleName(/Access.*قادمة/)
    expect((await details.boundingBox()).x).toBeGreaterThan(
        (await access.boundingBox()).x,
    )
    await access.click()
    await expect(details).toHaveAccessibleName(/Details.*تمت/)
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
})

test('a create page offers Cancel first and saves only on the last step', async (context) => {
    const schema = [
        wizard('create', { usesFormActions: true }),
        {
            type: 'slot',
            key: 'create.footer',
            props: { slot: 'footer' },
            schemaLayout: { alignment: 'start' },
            schema: [
                {
                    type: 'button',
                    key: 'create.footer.createAnother',
                    props: {
                        label: 'Create another',
                        submit: true,
                        arguments: { another: true },
                        resetFormAfterSubmit: [],
                    },
                },
                {
                    type: 'button',
                    key: 'create.footer.cancel',
                    props: { label: 'Cancel', url: '/' },
                },
            ],
        },
    ]
    const state = { name: '', owner: '' }
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'create',
                props: {
                    state,
                    requiresRequestId: true,
                    submitActionLabel: 'Create',
                },
                schema,
            },
        ],
        (input) => {
            requests.push(input)
            return input.method === 'submit'
                ? {
                      result: null,
                      submitted: { state, schema },
                      actionSuccess: { preserve: {} },
                  }
                : { result: true, validatedPaths: ['name'] }
        },
    )
    const cancel = page.getByRole('link', { name: 'Cancel' })
    const create = page.getByRole('button', { name: 'Create', exact: true })
    const another = page.getByRole('button', { name: 'Create another' })
    await expect(cancel).toBeVisible()
    await expect(create).toBeHidden()
    await expect(another).toBeHidden()
    await page.getByLabel('Project name').fill('Atlas')
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(cancel).toBeHidden()
    await expect(create).toBeVisible()
    await page.getByLabel('Project owner').fill('Ada')
    await another.click()
    await expect(cancel).toBeVisible()
    await expect(page.getByLabel('Project name')).toHaveValue('')
    expect(requests.map(({ method }) => method)).toEqual(['action', 'submit'])
    expect(requests[1].arguments).toEqual({
        another: true,
        requestId: expect.any(String),
    })
    expect(requests[1].state).toEqual({ name: 'Atlas', owner: 'Ada' })
})

test('a fresh step error takes focus without clearing other errors or drafts', async (context) => {
    const requests = []
    const updated = wizard('settings', {
        startStep: 2,
        stepQueryStringKey: 'stage',
        usesFormActions: true,
    })
    const initial = structuredClone(updated)
    initial.schema[2].schema.push({
        type: 'text-input',
        key: 'settings.setup.name.code',
        props: { name: 'code', label: 'Project code', type: 'text' },
    })
    const page = await renderRepeater(
        context,
        (route) => {
            const input = route.request().postDataJSON()
            requests.push(input)
            return route.fulfill({
                json:
                    input.method === 'submit'
                        ? {
                              result: null,
                              errors: {
                                  name: 'Name taken.',
                                  code: 'Code required.',
                                  owner: 'Unknown owner.',
                              },
                          }
                        : input.state.name === 'Atlas'
                          ? {
                                result: true,
                                validatedPaths: ['name'],
                                schema: [updated],
                            }
                          : {
                                result: null,
                                // A before-validation hook can reject the input before any rules run.
                                errors: { name: 'Try again.' },
                            },
            })
        },
        {
            component: initial,
            query: '?stage=stale&team=1#edit',
            state: { name: 'Taken', code: '', owner: 'Ada' },
        },
    )
    const name = page.getByRole('textbox', { name: 'Project name' })
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(name).toBeFocused()
    await expect(page.getByRole('button', { name: /Access/ })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Save' })).toHaveCount(0)
    await name.press('Enter')
    await expect(name).toHaveAccessibleDescription('Try again.')
    await expect(page.getByText('Code required.')).toBeVisible()
    await expect(name).toBeFocused()
    await name.fill('Atlas')
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
    const owner = page.getByRole('textbox', { name: 'Project owner' })
    await expect(owner).toHaveValue('Ada')
    await expect(owner).toHaveAccessibleDescription('Unknown owner.')
    await expect(page.getByText('Code required.')).toHaveCount(0)
    expect(page.url()).toContain('?stage=settings.setup.owner&team=1#edit')
    await page.getByRole('button', { name: 'Back' }).click()
    await expect(name).toHaveValue('Atlas')
    await expect(name).not.toHaveAttribute('aria-invalid', 'true')
    expect(requests.map(({ method }) => method)).toEqual([
        'submit',
        'action',
        'action',
    ])
    expect(requests[2].arguments).toEqual({
        currentStepKey: 'settings.setup.name',
        currentStepIndex: 0,
    })
    await assertAccessible(page)
})

test('custom step links respect the current skipping rule and move focus by key', async (context) => {
    const component = wizard('settings')
    component.expressions = {
        skippable: { eq: [{ state: 'name' }, { value: 'Atlas' }] },
    }
    for (const [step, target] of [
        [2, 3],
        [3, 2],
    ]) {
        component.schema[step].schema.push({
            type: 'step-link',
            key: `${component.schema[step].key}.jump`,
            props: { target: component.schema[target].key },
        })
    }
    const page = await renderRepeater(context, undefined, {
        component,
        state: { name: '', owner: '' },
    })
    const link = page.getByRole('button', { name: 'Jump from 0' })
    await link.click()
    await expect(link).toBeFocused()
    await page.getByRole('textbox', { name: 'Project name' }).fill('Atlas')
    await link.click()
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
    await page.getByRole('button', { name: 'Jump from 1' }).click()
    await expect(page.getByRole('group', { name: 'Details' })).toBeFocused()
})

test('a repeated field error stays on the step that Next validated', async (context) => {
    const component = wizard('settings', { startStep: 2 })
    component.schema[3].schema[0].props.name = 'name'
    component.schema.push({
        type: 'wizard-step',
        key: 'settings.setup.review',
        props: { label: 'Review' },
    })
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors: { name: 'Check the owner.' },
                    validatedPaths: ['name'],
                },
            }),
        { component, state: { name: 'Ada' } },
    )
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(
        page.getByRole('textbox', { name: 'Project owner' }),
    ).toBeFocused()
})

test('a hidden submit slot suppresses the default and Enter only invokes a submit action', async (context) => {
    const component = wizard('settings', { startStep: 2 })
    component.schemaLayout = { columns: { '@sm': 2 } }
    component.schema[3].gridContainer = true
    const empty = { eq: [{ state: 'owner' }, { value: '' }] }
    component.schema[0].schema[0].expressions = { disabled: empty }
    component.schema.push({
        type: 'slot',
        props: { slot: 'submitAction' },
        schema: [
            {
                type: 'button',
                key: 'settings.create',
                props: { label: 'Create', submit: true },
                hiddenWhen: empty,
            },
            {
                type: 'button',
                key: 'settings.archive',
                props: {
                    label: 'Archive',
                    action: { method: 'archive', writing: true },
                },
                hiddenWhen: empty,
            },
        ],
    })
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON().method)
            return route.fulfill({
                json: { result: null, errors: { owner: 'Unknown owner.' } },
            })
        },
        { component, state: { name: 'Atlas', owner: '' } },
    )
    const owner = page.getByRole('textbox', { name: 'Project owner' })
    const details = page.getByRole('button', { name: /Details/ })
    await expect(details).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Save' })).toHaveCount(0)
    await expect(
        page.getByRole('group', { name: 'Access' }).locator('[data-columns]'),
    ).toHaveCSS('grid-template-columns', /^\S+px \S+px$/)
    await owner.fill('Ada')
    await expect(details).toBeEnabled()
    await expect(page.getByRole('button', { name: 'Create' })).toBeVisible()
    await owner.press('Enter')
    await expect(owner).toHaveAccessibleDescription('Unknown owner.')
    expect(requests).toEqual(['submit'])
})

test('Next does not advance past an edit made during validation', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const sent = []
    const page = await renderRepeater(
        context,
        async (route) => {
            sent.push(route.request().postDataJSON().state.name)
            await release.promise
            return route.fulfill({
                json: { result: true, validatedPaths: ['name'] },
            })
        },
        { component: wizard('settings'), state: { name: 'First' } },
    )
    const next = page.getByRole('button', { name: 'Continue' })
    const name = page.getByRole('textbox', { name: 'Project name' })
    await next.click()
    await expect.poll(() => sent).toEqual(['First'])
    await name.fill('Revised')
    release.resolve()
    await expect(next).toBeEnabled()
    await expect(name).toHaveValue('Revised')
    await next.click()
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
    expect(sent).toEqual(['First', 'Revised'])
})

test('Next follows steps inserted or removed by validation before moving focus', async (context) => {
    const original = wizard('settings')
    const expanded = wizard('settings')
    expanded.schema.splice(
        3,
        0,
        {
            type: 'wizard-step',
            key: 'settings.setup.extra',
            props: { label: 'Shipping' },
            schema: [{ type: 'text', props: { content: 'Express delivery' } }],
        },
        {
            type: 'wizard-step',
            key: 'settings.setup.tracking',
            props: { label: 'Tracking' },
            schema: [{ type: 'text', props: { content: 'Delivery alerts' } }],
        },
    )
    const page = await renderRepeater(
        context,
        (route) => {
            const { currentStepIndex } = route
                .request()
                .postDataJSON().arguments
            return route.fulfill({
                json: {
                    result: true,
                    schema: [currentStepIndex ? original : expanded],
                },
            })
        },
        { component: original, state: { name: 'Atlas', owner: 'Ada' } },
    )
    const next = page.getByRole('button', { name: 'Continue' })
    await next.click()
    await expect(page.getByRole('group', { name: 'Shipping' })).toBeFocused()
    await next.click()
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
    await expect(page.getByRole('textbox')).toHaveValue('Ada')
})

test('removing the focused step moves focus to its replacement', async (context) => {
    const component = wizard('settings')
    component.schema[2].hiddenWhen = {
        eq: [{ state: 'name' }, { value: 'Hide' }],
    }
    const page = await renderRepeater(context, undefined, {
        component,
        state: { name: 'Atlas', owner: '' },
    })
    await page.getByRole('textbox', { name: 'Project name' }).fill('Hide')
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
})

test('a deferred autofocus field receives focus from its step when it loads', async (context) => {
    const component = wizard('settings', { skippable: true })
    const access = component.schema.pop()
    access.schema[0].props.autofocus = true
    component.schema.push({
        ...access,
        schema: undefined,
        lazyLoaded: { target: 'schema', fields: ['owner'] },
    })
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderRepeater(
        context,
        async (route) => {
            await release.promise
            return route.fulfill({ json: { result: access } })
        },
        { component, state: { name: 'Atlas', owner: '' } },
    )
    await page.getByRole('button', { name: /Access/ }).click()
    await expect(page.getByRole('group', { name: 'Access' })).toBeFocused()
    release.resolve()
    await expect(
        page.getByRole('textbox', { name: 'Project owner' }),
    ).toBeFocused()
})

test('a deferred step waits until validation reveals its first invalid field', async (context) => {
    const component = wizard('settings')
    const access = component.schema.pop()
    component.schema.push({
        ...access,
        schema: undefined,
        lazyLoaded: { target: 'schema', fields: ['owner'] },
    })
    const methods = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { method } = route.request().postDataJSON()
            methods.push(method)
            return route.fulfill({
                json:
                    method === 'submit'
                        ? {
                              result: null,
                              errors: { owner: 'Choose an owner.' },
                          }
                        : { result: access },
            })
        },
        { component, state: { name: 'Atlas', owner: '' } },
    )
    await expect(page.getByRole('textbox')).toHaveValue('Atlas')
    await page.getByRole('button', { name: 'Save' }).click()
    const owner = page.getByRole('textbox', { name: 'Project owner' })
    await expect(owner).toBeFocused()
    await expect(owner).toHaveAccessibleDescription('Choose an owner.')
    expect(methods).toEqual(['submit', 'filament:load'])
})

test('a dialog reveals an earlier step when a hook rejects one of its fields', async (context) => {
    const action = modalButton('create', { label: 'Create project' })
    const setup = wizard('editor', { usesFormActions: true, startStep: 2 })
    setup.schema.push({
        type: 'wizard-step',
        key: 'editor.setup.review',
        props: { label: 'Review' },
    })
    action.surfaces.modal.content = surfaceContent(
        { name: 'Atlas', owner: 'Ada' },
        [setup],
    )
    action.surfaces.modal.defaultFooter = true
    action.surfaces.modal.content.schema[1] = defaultFooter()
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: {
                        result: null,
                        errors: { name: 'Already taken.' },
                    },
                },
            }),
        { inForm: false, component: action },
    )
    await page.getByRole('button', { name: 'Create project' }).click()
    await expect(
        page.getByRole('textbox', { name: 'Project owner' }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Continue' }).click()
    const name = page.getByRole('textbox', { name: 'Project name' })
    await expect(name).toBeFocused()
    await expect(name).toHaveAccessibleDescription('Already taken.')
})

test('an action keeps its draft on Back, discards it on Cancel and applies once', async (context) => {
    const action = modalButton('create', { label: 'Create project' })
    action.surfaces.modal.content = surfaceContent({ name: '', owner: '' }, [
        wizard('editor', { usesFormActions: true }),
    ])
    action.surfaces.modal.defaultFooter = true
    action.surfaces.modal.content.schema[1] = defaultFooter()
    const applied = []
    const page = await renderRepeater(
        context,
        (route) => {
            const {
                method,
                arguments: { request },
            } = route.request().postDataJSON()
            if (method === 'applySurface' && request.state.name === 'Taken')
                return route.fulfill({
                    json: {
                        result: {
                            result: null,
                            errors: { name: 'Already taken.' },
                        },
                    },
                })
            if (method === 'applySurface') applied.push(request.state)
            return route.fulfill({
                json: {
                    result:
                        method === 'applySurface'
                            ? {
                                  result: null,
                                  completion: { close: true },
                                  submitted: {
                                      state: request.state,
                                      schema: action.surfaces.modal.content
                                          .schema[0].schema,
                                  },
                              }
                            : { result: true, validatedPaths: ['name'] },
                },
            })
        },
        { inForm: false, component: action },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    const name = page.getByRole('textbox', { name: 'Project name' })
    const owner = page.getByRole('textbox', { name: 'Project owner' })
    await button('Create project').click()
    await expect(button('Apply')).toHaveCount(0)
    await name.fill('Draft')
    await button('Continue').click()
    await owner.fill('Ada')
    await button('Back').click()
    await expect(name).toHaveValue('Draft')
    await button('Cancel').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    expect(applied).toEqual([])
    await button('Create project').click()
    await expect(name).toHaveValue('')
    await name.fill('Taken')
    await name.press('Enter')
    await expect(owner).toHaveValue('')
    await owner.fill('Grace')
    await owner.press('Enter')
    await expect(name).toBeFocused()
    await expect(name).toHaveAccessibleDescription('Already taken.')
    await name.fill('Atlas')
    await button('Continue').click()
    await expect(owner).toHaveValue('Grace')
    await button('Apply').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    expect(applied).toEqual([{ name: 'Atlas', owner: 'Grace' }])
})

test('repeated wizards reveal only the invalid row and keep independent selections', async (context) => {
    const members = ['ada', 'grace']
    const rows = repeater(members)
    for (const item of rows.schema) {
        item.schema = [
            wizard(
                item.key,
                { skippable: true },
                `members.${item.props.item}.`,
            ),
        ]
    }
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors: { 'members.grace.owner': 'Missing owner.' },
                },
            }),
        {
            component: rows,
            state: {
                members,
                'members.ada.name': 'Atlas',
                'members.grace.name': 'Nova',
                'members.ada.owner': '',
                'members.grace.owner': '',
            },
        },
    )
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(
        page.getByRole('textbox', { name: 'Project owner' }),
    ).toBeFocused()
    await expect(
        page.getByRole('textbox', { name: 'Project name' }),
    ).toHaveValue('Atlas')
    await page.getByRole('button', { name: /Access.*Upcoming/ }).click()
    await expect(
        page.getByRole('textbox', { name: 'Project owner' }),
    ).toHaveCount(2)
})
