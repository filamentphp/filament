import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const options = [
    { value: 'tailwind', label: 'Tailwind CSS' },
    { value: 'alpine', label: 'Alpine.js' },
    { value: 'laravel', label: 'Laravel' },
    { value: 'cafe', label: 'Café' },
    { value: 'livewire', label: 'Livewire', disabled: true },
    { value: 'filament', label: 'Filament', disabled: true },
]

function form(technologies, props = {}) {
    return {
        type: 'form',
        key: 'settings',
        props: { state: { technologies }, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'checkbox-list',
                key: 'settings.technologies',
                props: {
                    name: 'technologies',
                    label: 'Technologies',
                    helperText: null,
                    required: false,
                    disabled: false,
                    live: null,
                    options,
                    descriptions: { alpine: 'Composes behavior in markup' },
                    searchable: true,
                    searchPrompt: 'Search technologies',
                    noSearchResultsMessage: 'No technologies found.',
                    bulkToggleable: true,
                    minItems: null,
                    maxItems: null,
                    ...props,
                },
            },
        ],
    }
}

// A successful submission without `submitted` would leave the form waiting to navigate.
function recorder(requests, settings) {
    return (request) => {
        requests.push(request)
        return {
            result: null,
            submitted: { state: request.state, schema: settings.schema },
        }
    }
}

async function submitted(page, requests) {
    const count = requests.length
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(count + 1)

    return requests.at(-1).state.technologies
}

test('`CheckboxList` searches labels and descriptions without unchecking hidden options', async (context) => {
    const requests = []
    const settings = form(['laravel'])
    const page = await schemaPage(
        context,
        [settings],
        recorder(requests, settings),
    )
    await addTheme(page)
    const group = page.getByRole('group', { name: 'Technologies' })
    const search = group.getByRole('searchbox', { name: 'Search technologies' })
    await expect(search).toHaveAttribute('placeholder', 'Search technologies')

    await search.fill('TAIL')
    await expect(group.getByRole('checkbox')).toHaveCount(1)
    await group.getByRole('checkbox', { name: 'Tailwind CSS' }).click()
    await search.fill('cafe')
    await expect(group.getByRole('checkbox', { name: 'Café' })).toBeVisible()
    await search.fill('markup')
    await expect(
        group.getByRole('checkbox', {
            name: 'Alpine.js Composes behavior in markup',
        }),
    ).toBeVisible()
    await expect(group.getByRole('status')).toBeEmpty()
    await search.fill('rails')
    await expect(group.getByRole('checkbox')).toHaveCount(0)
    await expect(group.getByRole('status')).toHaveText('No technologies found.')
    await search.press('Enter')
    expect(requests).toHaveLength(0)

    expect(await submitted(page, requests)).toEqual(['laravel', 'tailwind'])
    await search.fill('')
    await expect(group.getByRole('checkbox', { name: 'Laravel' })).toBeChecked()
    await checkAccessibility(page)
})

test('`CheckboxList` select all and deselect all change only the enabled options that the search shows', async (context) => {
    const requests = []
    const settings = form(['filament'], { columns: { default: 2 } })
    const page = await schemaPage(
        context,
        [settings],
        recorder(requests, settings),
    )
    await addTheme(page)
    const group = page.getByRole('group', { name: 'Technologies' })
    const selectAll = group.getByRole('button', {
        name: 'Select all',
        exact: true,
    })
    const deselectAll = group.getByRole('button', { name: 'Deselect all' })
    await expect(deselectAll).toHaveCount(0)

    await selectAll.focus()
    await page.keyboard.press('Enter')
    await expect(selectAll).toHaveCount(0)
    await expect(deselectAll).toBeFocused()
    await expect(
        group.getByRole('checkbox', { name: 'Livewire' }),
    ).not.toBeChecked()
    expect(await submitted(page, requests)).toEqual([
        'filament',
        'tailwind',
        'alpine',
        'laravel',
        'cafe',
    ])

    await group.getByRole('searchbox').fill('a')
    await expect(group.getByRole('checkbox')).toHaveCount(5)
    await group.getByRole('searchbox').fill('al')
    await deselectAll.click()
    await expect(deselectAll).toHaveCount(0)
    await expect(selectAll).toBeFocused()
    expect(await submitted(page, requests)).toEqual([
        'filament',
        'tailwind',
        'laravel',
        'cafe',
    ])

    await group.getByRole('searchbox').fill('')
    await deselectAll.click()
    await expect(
        group.getByRole('checkbox', { name: 'Filament' }),
    ).toBeChecked()
    await expect(deselectAll).toHaveCount(0)
    expect(await submitted(page, requests)).toEqual(['filament'])
})

test('`CheckboxList` stops checking options at `maxItems`', async (context) => {
    const requests = []
    const settings = form(['tailwind'], { maxItems: 3, searchable: false })
    const page = await schemaPage(
        context,
        [settings],
        recorder(requests, settings),
    )
    const group = page.getByRole('group', { name: 'Technologies' })
    await expect(group.getByRole('searchbox')).toHaveCount(0)
    await group.getByRole('checkbox', { name: 'Laravel' }).click()
    await expect(group.getByRole('checkbox', { name: 'Café' })).toBeEnabled()

    await group.getByRole('button', { name: 'Select all', exact: true }).click()
    await expect(
        group.getByRole('button', { name: 'Select all', exact: true }),
    ).toHaveCount(0)
    await expect(group.getByRole('checkbox', { name: 'Café' })).toBeDisabled()
    await expect(group.getByRole('checkbox', { name: 'Laravel' })).toBeEnabled()
    expect(await submitted(page, requests)).toEqual([
        'tailwind',
        'laravel',
        'alpine',
    ])

    await group.getByRole('checkbox', { name: 'Laravel' }).click()
    await expect(group.getByRole('checkbox', { name: 'Café' })).toBeEnabled()
    await expect(
        group.getByRole('button', { name: 'Select all', exact: true }),
    ).toBeVisible()
})

test('`CheckboxList` moves focus to an enabled control when no bulk button remains', async (context) => {
    // The disabled checked options fill `maxItems`, so select all stays hidden and the unchecked options stay disabled.
    const settings = form(['livewire', 'filament', 'tailwind'], { maxItems: 2 })
    const page = await schemaPage(context, [settings])
    const group = page.getByRole('group', { name: 'Technologies' })
    const deselectAll = group.getByRole('button', { name: 'Deselect all' })

    await deselectAll.focus()
    await page.keyboard.press('Enter')
    await expect(deselectAll).toHaveCount(0)
    await expect(
        group.getByRole('button', { name: 'Select all', exact: true }),
    ).toHaveCount(0)
    await expect(
        group.getByRole('checkbox', { name: 'Tailwind CSS' }),
    ).toBeDisabled()
    await expect(group.getByRole('searchbox')).toBeFocused()
})
