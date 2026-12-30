import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const labels = {
    0: 'Ada',
    locked: 'Grace',
    '9007199254740993': 'Margaret',
    'user/4': 'Dorothy',
}

function fixture(value, props = {}) {
    const multiple = Array.isArray(value)
    const form = {
        type: 'form',
        key: 'team',
        props: { state: { members: value }, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'modalTableSelect',
                key: 'team.members',
                props: {
                    name: 'members',
                    label: 'Members',
                    helperText: 'Choose from the directory.',
                    placeholder: 'Nobody selected',
                    multiple,
                    badge: multiple,
                    badgeColor: 'success',
                    optionLabels: Object.fromEntries(
                        [value]
                            .flat()
                            .filter(Boolean)
                            .map((key) => [key, labels[key]]),
                    ),
                    selectAction: {
                        label: 'Choose members',
                        trigger: 'link',
                        icon: 'forms::components.modal-table-select.actions.select',
                    },
                    modal: {
                        heading: 'Directory',
                        description: 'Search by name',
                        width: '4xl',
                        autofocus: true,
                        slideOver: multiple,
                        submitActionLabel: 'Confirm selection',
                        cancelActionLabel: 'Cancel',
                    },
                    ...props,
                },
            },
        ],
    }
    const requests = []
    const snapshots = new Map()
    const respond = (request) => {
        requests.push(request)
        const { method, arguments: input, state } = request
        if (method === 'submit' && props.required && !state.members)
            return { result: null, errors: { members: 'Choose someone.' } }
        if (method !== 'getRecords') return { result: null }

        const chosen = new Set(
            input.initialize
                ? [state.members].flat().filter(Boolean)
                : snapshots.get(input.selection),
        )
        if (!multiple && input.select) chosen.clear()
        for (const key of input.select ?? []) chosen.add(key)
        for (const key of input.deselect ?? []) chosen.delete(key)
        const selectedOptions = [...chosen].map((value) => ({
            value,
            label: input.confirm
                ? `${labels[value]} (verified)`
                : labels[value],
        }))
        if (input.confirm) return { result: { selectedOptions } }

        const token = `token-${snapshots.size}`
        snapshots.set(token, chosen)
        const {
            page = 1,
            search,
            columnSearches,
            filters = {},
            sort = null,
            direction = 'asc',
        } = input
        const matches = Object.keys(labels).filter((key) =>
            [search, columnSearches?.name, filters.name].every(
                (term) => !term || labels[key].includes(term),
            ),
        )
        return {
            result: {
                selectedOptions,
                ...(chosen.size && {
                    recordSelection: {
                        token,
                        count: chosen.size,
                        all: false,
                        excluded: 0,
                    },
                }),
                maxSelectableRecords: multiple ? 3 : 1,
                columns: [
                    {
                        name: 'name',
                        label: 'Name',
                        sortable: true,
                        individuallySearchable: true,
                    },
                ],
                records: matches.slice((page - 1) * 2, page * 2).map((key) => ({
                    key,
                    cells: [
                        { type: 'text-column', props: { state: labels[key] } },
                    ],
                    selectable: key !== 'locked',
                    selected: chosen.has(key),
                })),
                searchable: true,
                searchOnBlur: true,
                search,
                columnSearches,
                sort,
                direction,
                filters: [
                    {
                        type: 'text-input',
                        props: {
                            name: 'name',
                            label: 'Member name',
                            type: 'text',
                        },
                    },
                ],
                appliedFilters: filters,
                page,
                perPage: 2,
                total: matches.length,
                paginationPageOptions: [2],
                hasRecordUrl: false,
                emptyState: [
                    {
                        type: 'slot',
                        props: { slot: 'emptyState' },
                        schema: [
                            {
                                type: 'empty-state',
                                props: {
                                    heading: 'No members found',
                                    description: null,
                                },
                            },
                        ],
                    },
                ],
            },
        }
    }
    return { form, respond, requests }
}

test('`ModalTableSelect` reviews the table snapshot across pages, searches and filters before a single commit', async (context) => {
    const { form, respond, requests } = fixture(['user/4'], {
        live: { onBlur: false, debounce: null },
    })
    const page = await schemaPage(context, [form], respond)
    const trigger = page.getByRole('button', { name: 'Choose members' })
    const dialog = page.getByRole('dialog', { name: 'Directory' })
    const confirm = dialog.getByRole('button', { name: 'Confirm selection' })
    const search = dialog.getByRole('searchbox', {
        name: 'Search',
        exact: true,
    })
    const column = dialog.getByRole('searchbox', { name: 'Search Name' })
    const review = dialog.locator('.fi-fo-modal-table-select-review')
    const badges = page.locator(
        '.fi-fo-modal-table-select-badges-ctn .fi-badge',
    )
    await expect(badges).toHaveText(['Dorothy'])
    expect(requests).toHaveLength(0)
    await trigger.press('Enter')
    await expect(search).toBeFocused()
    await expect(dialog).toHaveAttribute('data-fi-presentation', 'slideover')
    await expect(review).toContainText('1 record selected across pages.')
    await expect(
        dialog.getByRole('button', { name: 'Select all matching' }),
    ).toHaveCount(0)
    await expect(
        dialog.getByRole('checkbox', { name: 'Select record locked' }),
    ).toBeDisabled()
    await checkAccessibility(page)
    await dialog
        .getByRole('checkbox', { name: 'Select current page' })
        .press('Space')
    await expect(
        dialog.getByRole('checkbox', { name: 'Select record 0' }),
    ).toBeChecked()
    await dialog.getByRole('button', { name: 'Next', exact: true }).click()
    await expect(
        dialog.getByRole('checkbox', { name: 'Select record user/4' }),
    ).toBeChecked()
    await search.fill('Margaret')
    await search.press('Enter')
    await expect(
        dialog.getByRole('button', { name: 'Remove search: Margaret' }),
    ).toBeVisible()
    await column.fill('Mar')
    await column.press('Enter')
    await expect(
        dialog.getByRole('button', { name: 'Remove search: Name: Mar' }),
    ).toBeVisible()
    await dialog
        .getByRole('checkbox', { name: 'Select record 9007199254740993' })
        .press('Space')
    await expect(review).toContainText('3 records selected across pages.')
    await expect(dialog.locator('[aria-live="polite"]')).toContainText(
        '3 records selected.',
    )
    await dialog.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(
        dialog.getByRole('columnheader', { name: 'Name', exact: true }),
    ).toHaveAttribute('aria-sort', 'ascending')
    await dialog.getByRole('button', { name: 'Filters', exact: true }).click()
    await page.getByRole('textbox', { name: 'Member name' }).fill('Nobody')
    await page.getByRole('button', { name: 'Apply filters' }).click()
    await expect(
        dialog.getByRole('heading', { name: 'No members found' }),
    ).toBeVisible()
    await dialog.getByRole('button', { name: 'Remove Dorothy' }).press('Enter')
    await expect(
        dialog.getByRole('button', { name: 'Remove Ada' }),
    ).toBeFocused()
    await expect(review).toContainText('2 records selected across pages.')
    await expect(badges).toHaveText(['Dorothy'])
    expect(requests[0].arguments).toEqual({ initialize: true })
    for (const [index, request] of requests.entries()) {
        expect(request).toMatchObject({
            form: 'team',
            component: 'team.members',
            method: 'getRecords',
            state: { members: ['user/4'] },
        })
        if (!index) continue
        expect(request.arguments.selection).toBe(`token-${index - 1}`)
        expect(request.arguments).not.toHaveProperty('initialize')
    }
    expect(requests.at(-1).arguments).toMatchObject({
        deselect: ['user/4'],
        search: 'Margaret',
        columnSearches: { name: 'Mar' },
        filters: { name: 'Nobody' },
        sort: 'name',
    })
    const token = `token-${requests.length - 1}`
    await confirm.press('Space')
    await expect(dialog).toBeHidden()
    await expect(trigger).toBeFocused()
    await expect(badges).toHaveText(['Ada (verified)', 'Margaret (verified)'])
    await expect.poll(() => requests.at(-1).method).toBe('afterStateUpdated')
    expect(requests.at(-2).arguments).toEqual({
        confirm: true,
        selection: token,
    })
    expect(requests.filter(({ method }) => method !== 'getRecords')).toEqual([
        expect.objectContaining({
            method: 'afterStateUpdated',
            updated: ['members'],
            state: { members: ['0', '9007199254740993'] },
        }),
    ])
})

test('`ModalTableSelect` cancels, replaces and clears a single choice without submitting its form', async (context) => {
    const { form, respond, requests } = fixture(null, {
        required: true,
        selectAction: {
            label: 'Change',
            icon: 'forms::components.modal-table-select.actions.select',
        },
    })
    const page = await schemaPage(context, [form], respond)
    const trigger = page.getByRole('button', { name: 'Change' })
    const save = page.getByRole('button', { name: 'Save' })
    const field = page.locator('.fi-fo-modal-table-select')
    const dialog = page.getByRole('dialog')
    const ada = dialog.getByRole('checkbox', { name: 'Select record 0' })
    const confirm = dialog.getByRole('button', { name: 'Confirm selection' })
    await expect(field).toContainText('Nobody selected')
    await expect(trigger.locator('svg')).toBeVisible()
    await expect(trigger).toHaveText('Change')
    await save.click()
    await expect(trigger).toBeFocused()
    await expect(trigger).toHaveAccessibleDescription(
        'Choose from the directory. Choose someone.',
    )
    await trigger.press('Space')
    await ada.press('Space')
    await expect(ada).toBeChecked()
    await expect(
        dialog.getByRole('checkbox', { name: 'Select current page' }),
    ).toHaveCount(0)
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await expect(field).toContainText('Nobody selected')
    await trigger.click()
    await expect(ada).not.toBeChecked()
    await ada.click()
    await expect(ada).toBeChecked()
    await confirm.click()
    await expect(field).toContainText('Ada (verified)')
    await expect(trigger).toHaveText('')
    await trigger.click()
    await expect(ada).toBeChecked()
    await dialog.getByRole('button', { name: 'Next', exact: true }).click()
    await dialog
        .getByRole('checkbox', { name: 'Select record user/4' })
        .press('Space')
    await expect(
        dialog.getByRole('button', { name: 'Remove Dorothy' }),
    ).toBeVisible()
    await expect(
        dialog.getByRole('button', { name: 'Remove Ada' }),
    ).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(field).toContainText('Ada (verified)')
    await trigger.click()
    await dialog.getByRole('button', { name: 'Remove Ada' }).press('Enter')
    await expect(ada).not.toBeChecked()
    await expect(dialog.locator(':focus')).toContainText('No records selected.')
    await confirm.click()
    await expect(field).toContainText('Nobody selected')
    await expect(trigger).toHaveText('Change')
    expect(requests.at(-1).arguments).toEqual({ confirm: true })
    expect(
        requests.filter(({ method }) => method !== 'getRecords'),
    ).toHaveLength(1)
    await save.click()
    await expect.poll(() => requests.at(-1).method).toBe('submit')
    expect(requests.at(-1).state).toEqual({ members: null })
})

test('`ModalTableSelect` can restart a stale selection without clearing the field on cancel', async (context) => {
    const { form, respond, requests } = fixture(['locked'])
    const page = await schemaPage(context, [form], respond)
    await page.route(
        'http://filament.test/',
        (route) =>
            route.fulfill({
                status: 422,
                json: {
                    errors: {
                        'arguments.selection': ['Select the records again.'],
                    },
                },
            }),
        { times: 1 },
    )
    const dialog = page.getByRole('dialog')
    await page.getByRole('button', { name: 'Choose members' }).click()
    await expect(dialog.getByRole('alert')).toHaveText(
        'Select the records again.',
    )
    await dialog.getByRole('button', { name: 'Clear selection' }).click()
    await expect(
        dialog.getByRole('checkbox', { name: 'Select record 0' }),
    ).toBeVisible()
    expect(requests.at(-1).arguments).toEqual({ initialize: false })
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.at(-1).method).toBe('submit')
    expect(requests.at(-1).state).toEqual({ members: ['locked'] })
})

for (const multiple of [false, true]) {
    test(`\`ModalTableSelect\` keeps the draft when ${multiple ? 'removal' : 'confirmation'} rejects an expired selection`, async (context) => {
        const { form, respond } = fixture(multiple ? ['user/4'] : 'user/4')
        const page = await schemaPage(context, [form], respond)
        const dialog = page.getByRole('dialog')
        await page.getByRole('button', { name: 'Choose members' }).click()
        await dialog.getByRole('checkbox', { name: 'Select record 0' }).click()
        const remove = dialog.getByRole('button', { name: 'Remove Ada' })
        await expect(remove).toBeVisible()
        await page.route('http://filament.test/', (route) =>
            route.request().postDataJSON().arguments.selection
                ? route.fulfill({
                      status: 422,
                      json: {
                          errors: {
                              'arguments.selection': ['Selection expired.'],
                          },
                      },
                  })
                : route.fallback(),
        )
        if (multiple) await remove.click()
        else
            await dialog
                .getByRole('button', { name: 'Confirm selection' })
                .click()
        await expect(
            dialog.getByRole('alert').filter({ hasText: 'Selection expired.' }),
        ).toBeVisible()
        await expect(remove).toBeVisible()
        await dialog
            .getByRole('button', { name: 'Clear selection' })
            .press('Space')
        await expect(dialog.locator(':focus')).toContainText(
            'No records selected.',
        )
        await dialog.getByRole('button', { name: 'Cancel' }).click()
        await expect(page.locator('.fi-fo-modal-table-select')).toContainText(
            'Dorothy',
        )
    })
}

test('`ModalTableSelect` can reach later pages when no records on the first page are eligible', async (context) => {
    const { form, respond } = fixture([])
    const page = await schemaPage(context, [form], (request) => {
        const response = respond(request)
        if (response.result?.page === 1) response.result.records = []
        return response
    })
    await page.getByRole('button', { name: 'Choose members' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toContainText('No members found')
    const next = dialog.getByRole('button', { name: 'Next', exact: true })
    await expect(next).toBeVisible()
    await next.click()
    await expect(dialog.getByText('Dorothy')).toBeVisible()
})

test('`ModalTableSelect` refuses incomplete reads, blocks pending changes and ignores late confirmation after dismissal', async (context) => {
    const { form, respond, requests } = fixture([])
    const change = Promise.withResolvers()
    const confirmation = Promise.withResolvers()
    let failed = false
    const page = await schemaPage(context, [form], async (request) => {
        const response = respond(request)
        if (requests.length === 1) return { result: null }
        if (request.arguments.deselect) {
            delete response.result.selectedOptions
            return response
        }
        if (request.arguments.select) await change.promise
        if (request.arguments.confirm) {
            if (!failed) {
                failed = true
                return { result: { selectedOptions: [] } }
            }
            await confirmation.promise
        }
        return response
    })
    const trigger = page.getByRole('button', { name: 'Choose members' })
    const dialog = page.getByRole('dialog')
    const confirm = dialog.getByRole('button', { name: 'Confirm selection' })
    await trigger.click()
    await expect(dialog.getByRole('alert')).toContainText(
        'Could not load records.',
    )
    await dialog.getByRole('button', { name: 'Retry' }).click()
    await dialog
        .getByRole('checkbox', { name: 'Select record 0' })
        .press('Space')
    await expect(confirm).toBeDisabled()
    await confirm.press('Enter')
    expect(requests.some(({ arguments: input }) => input.confirm)).toBe(false)
    change.resolve()
    await expect(confirm).toBeEnabled()
    const remove = dialog.getByRole('button', { name: 'Remove Ada' })
    await remove.click()
    await expect(dialog.getByRole('alert')).toContainText(
        'Could not load records.',
    )
    await expect(remove).toBeVisible()
    await confirm.click()
    await expect(
        dialog.locator('.fi-fo-modal-table-select-error'),
    ).toContainText('Could not load records.')
    expect(requests.at(-1).arguments.selection).toBe(
        requests.at(-2).arguments.selection,
    )
    await confirm.click()
    await expect
        .poll(
            () =>
                requests.filter(({ arguments: input }) => input.confirm).length,
        )
        .toBe(2)
    await page.keyboard.press('Escape')
    await expect(trigger).toBeFocused()
    await trigger.click()
    confirmation.resolve()
    await expect(
        dialog.getByRole('checkbox', { name: 'Select record 0' }),
    ).not.toBeChecked()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.locator('.fi-fo-modal-table-select')).toContainText(
        'Nobody selected',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.at(-1).method).toBe('submit')
    expect(requests.at(-1).state).toEqual({ members: [] })
})

test('`ModalTableSelect` keeps disabled labels, group descriptions and localized review controls in RTL', async (context) => {
    const { form, respond } = fixture(['user/4', '0'], { badge: false })
    const disabled = fixture(['0'], {
        name: 'owner',
        label: 'Owner',
        disabled: true,
        selectAction: undefined,
        modal: undefined,
    }).form.schema[0]
    form.schema.push({ ...disabled, key: 'team.owner' })
    form.props.state.owner = ['0']
    const page = await schemaPage(context, [form], respond, (page) =>
        page.addInitScript(() => {
            window.exampleLocalization = {
                locale: 'ar',
                direction: 'rtl',
                translations: {
                    'filament-forms::components.select.actions.remove_option.label':
                        'إزالة :label',
                    'filament-tables::table.selection_indicator.selected_count_across_pages':
                        'تم تحديد :count',
                    'filament-tables::table.selection_indicator.maximum':
                        ':summary، الحد :count',
                },
            }
        }),
    )
    const disabledField = page.getByRole('group', { name: 'Owner' })
    await expect(disabledField).toHaveAccessibleDescription(
        'Choose from the directory.',
    )
    await expect(disabledField.locator('.fi-badge')).toHaveText('Ada')
    await expect(disabledField.getByRole('button')).toHaveCount(0)
    await expect(page.getByRole('group', { name: 'Members' })).toContainText(
        'Dorothy, Ada',
    )
    await page.getByRole('button', { name: 'Choose members' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toHaveAttribute('dir', 'rtl')
    await expect(dialog).toContainText('تم تحديد 2، الحد 3')
    await expect(
        dialog.getByRole('button', { name: 'إزالة Dorothy' }),
    ).toBeVisible()
})
