import axe from 'axe-core'
import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import {
    modalButton,
    renderRepeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

async function renderSelect(context, search, pathname = '/') {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/select.tsx'],
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.route('http://select.test/**', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<!doctype html><html lang="en"><title>Select test</title><body><div id="root"></div></body></html>',
        }),
    )
    if (search) {
        await page.route('http://select.test/search', search)
        await page.clock.install()
    }
    await page.goto(`http://select.test${pathname}`)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    if (pathname.startsWith('/pages')) await addTheme(page)

    return page
}

test('managed actions follow local changes in mode, capacity and eligibility', async (context) => {
    const slot = 'settings.owner.@suffixActions'
    const is = (value) => ({ eq: [{ state: 'name' }, { value }] })
    const choices = [{ value: '0', label: 'Ada' }]
    const schema = (mode) => [
        surfaceField('settings'),
        {
            type: 'select',
            key: 'settings.owner',
            hiddenWhen: is('hidden'),
            props: {
                name: 'owner',
                label: 'Owner',
                options: choices,
                managesOptions: true,
            },
            expressions: {
                multiple: {
                    in: [{ state: 'name' }, { value: ['full', 'open'] }],
                },
                maxItems: { if: [is('full'), { value: 1 }, { value: 2 }] },
                options: {
                    if: [
                        is('locked'),
                        { value: [{ ...choices[0], disabled: true }] },
                        { value: choices },
                    ],
                },
            },
            schema: [
                {
                    type: 'slot',
                    key: slot,
                    props: { slot: 'suffixActions' },
                    schema: [
                        ...(mode === 'full'
                            ? []
                            : [
                                  modalButton(`${slot}.createOption`, {
                                      label: 'Create',
                                  }),
                              ]),
                        ...(mode === 'single'
                            ? [modalButton(`${slot}.editOption`)]
                            : []),
                    ],
                },
            ],
        },
    ]
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { method, state } = route.request().postDataJSON()
            assert.equal(method, 'afterStateUpdated')
            requests.push(state.name)
            return route.fulfill({
                json: { result: null, schema: schema(state.name) },
            })
        },
        { state: { name: 'full', owner: ['0'] }, component: schema('full') },
    )
    const mode = page.getByRole('textbox', { name: 'Member name' })
    const create = page.getByRole('button', { name: 'Create' })
    const edit = page.getByRole('button', { name: 'Edit' })
    await mode.fill('open')
    await expect(create).toBeVisible()
    await mode.fill('full')
    await expect(create).toBeHidden()
    await mode.fill('hidden')
    await expect(page.getByLabel('Owner', { exact: true })).toBeHidden()
    await mode.fill('single')
    await expect(edit).toBeVisible()
    await mode.fill('locked')
    await expect(edit).toBeHidden()
    await mode.fill('single')
    await expect(edit).toBeVisible()
    await mode.fill('open')
    await expect(edit).toBeHidden()
    assert.deepEqual(requests, [
        'open',
        'full',
        'single',
        'locked',
        'single',
        'open',
    ])
})

test('editing a selected record refreshes a retained remote search even if its label did not change', async (context) => {
    const slot = 'settings.owner.@suffixActions'
    const disabled = { eq: [{ state: 'name' }, { value: 'Locked' }] }
    const edit = modalButton(`${slot}.editOption`, { label: 'Edit owner' })
    edit.expressions = { disabled }
    const schema = [
        surfaceField('settings'),
        {
            type: 'select',
            key: 'settings.owner',
            props: {
                name: 'owner',
                label: 'Owner',
                options: [],
                optionLabels: { 0: 'Ada' },
                searchesServer: true,
                searchable: true,
                searchDebounce: 0,
                managesOptions: true,
            },
            expressions: { disabled },
            schema: [
                {
                    type: 'slot',
                    key: slot,
                    props: { slot: 'suffixActions' },
                    schema: [edit],
                },
            ],
        },
    ]
    let department = 'Sales'
    const page = await renderRepeater(
        context,
        async (route) => {
            const { method, arguments: args } = route.request().postDataJSON()
            if (method === 'search') {
                return route.fulfill({
                    json: {
                        result:
                            args.search === department
                                ? [{ value: '0', label: 'Ada' }]
                                : [],
                    },
                })
            }
            if (method === 'prepareSurface') {
                return route.fulfill({
                    json: {
                        result: surfaceContent({ name: department }, [
                            surfaceField(),
                        ]),
                    },
                })
            }
            assert.equal(method, 'applySurface')
            department = args.request.state.name
            return route.fulfill({
                json: {
                    schema,
                    result: {
                        result: false,
                        submitted: {
                            state: args.request.state,
                            schema: [surfaceField()],
                        },
                        completion: { close: true },
                    },
                },
            })
        },
        { state: { name: 'Locked', owner: '0' }, component: schema },
    )

    const trigger = page.getByRole('button', { name: 'Edit owner' })
    const draft = page.getByRole('textbox', { name: 'Member name' })
    await expect(trigger).toBeDisabled()
    await draft.fill('Unsaved')
    const owner = page.getByRole('combobox', { name: 'Owner', exact: true })
    await owner.click()
    const search = page.getByLabel('Search owner', { exact: true })
    await search.fill('Sales')
    await expect(page.getByRole('option', { name: 'Ada' })).toBeVisible()
    await search.press('Escape')
    await trigger.click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('textbox').fill('Support')
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(dialog).toBeHidden()
    await owner.click()
    await expect(search).toHaveValue('Sales')
    await expect(page.getByText('No options match your search.')).toBeVisible()
    await expect(draft).toHaveValue('Unsaved')
})

test('the native single select preserves keyboard choices across search changes and resets', async (context) => {
    const page = await renderSelect(context, undefined, '/presentation')
    const state = page.getByRole('combobox', { name: 'State' })
    await expect(state).toHaveAccessibleDescription('Publication state')
    await expect(state).toHaveValue('draft')
    await expect(
        state.locator('optgroup[label=Statuses] option[value=review]'),
    ).toBeDisabled()
    await state.press('ArrowDown')
    await expect(state).toHaveValue('published')
    const toggle = page.getByRole('button', { name: 'Toggle search' })
    await toggle.click()
    await expect(state).toHaveText('Published')
    await toggle.click()
    await expect(state).toHaveValue('published')
    const archived = page.getByRole('combobox', { name: 'Archived' })
    for (let reset = 0; reset < 2; reset++) {
        await state.selectOption('published')
        await archived.selectOption('draft')
        await page.getByRole('button', { name: 'Reset' }).click()
        await expect(state).toHaveValue('draft')
        await expect(archived).toHaveValue('missing')
        await expect(
            page.getByRole('combobox', { name: 'Controlled' }),
        ).toHaveValue('published')
    }
    await toggle.click()
    await expect(state).toHaveText('Draft')
})

test('rich choices keep plain names and IDs through filtering, remote search and selection', async (context) => {
    const page = await renderSelect(context, undefined, '/presentation')
    const control = page.getByRole('combobox', { name: 'Owner' })
    const author = page.getByRole('option', {
        name: 'Ada & Eve Owner',
        exact: true,
    })
    await control.click()
    await expect(author.locator('strong')).toHaveText('Ada & Eve')
    await expect(
        page.getByRole('option', { name: '<b>Literal</b>' }),
    ).toBeVisible()
    await expect(page.locator('b, a')).toHaveCount(0)
    await page.keyboard.press('Escape')
    await page.getByRole('button', { name: 'Toggle search' }).click()
    await control.click()
    const input = page.getByLabel('Search owner')
    await input.fill('strong')
    await expect(author).toHaveCount(0)
    await input.fill('Eve Owner')
    await author.click()
    await expect(control.locator('strong')).toHaveText('Ada & Eve')
    await expect(page.getByLabel('Selection')).toHaveText('"007"')
    await page.getByRole('combobox', { name: 'Writers' }).fill('Ada')
    await expect(author.locator('strong')).toHaveText('Ada & Eve')
    await author.click()
    await expect(
        page.getByRole('button', { name: 'Remove Ada & Eve Owner' }),
    ).toBeVisible()
    await expect(page.locator('.fi-badge strong')).toHaveText('Ada & Eve')
    await expect(page.locator('a')).toHaveCount(0)
    await expect(page.getByLabel('Selection')).toHaveText('["007"]')
})

test('a `Select` falls back to the chosen value for missing prototype-named labels', async (context) => {
    for (const value of ['constructor', 'toString', '__proto__']) {
        const page = await renderSelect(context, undefined, `/?value=${value}`)
        await expect(
            page.getByRole('combobox', { name: 'Owner', exact: true }),
        ).toHaveText(value)
        await page.close()
    }
})

test('a single `Select` selects by keyboard, skips disabled options, dismisses without changing, and resets', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const control = page.getByRole('combobox', { name: 'Status', exact: true })

    await expect(control).toHaveText('Draft')
    await control.click()
    await expect(page.getByRole('option', { name: 'In review' })).toBeDisabled()
    await expect(page.getByLabel('Search status')).toHaveCount(0)
    await page.keyboard.press('Home')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await expect(control).toHaveText('Published')
    await expect(page.getByLabel('Single change')).toHaveText('"published"')
    await expect(control).toBeFocused()
    await expect(page.getByRole('listbox')).toHaveCount(0)

    await control.click()
    await page.keyboard.press('Home')
    await page.keyboard.press('Escape')
    await expect(control).toHaveText('Published')
    await expect(control).toBeFocused()
    await expect(page.getByLabel('Submission')).toHaveText('Not submitted')

    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await expect(control).toHaveText('Draft')
    await expect(page.getByLabel('Single change')).toHaveText('"draft"')
})

test('a searchable `Select` filters local options, handles no matches, and preserves selection when reconfigured', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const control = page.getByRole('combobox', { name: 'Status', exact: true })

    await page.getByRole('button', { name: 'Change searchable' }).click()
    await control.click()
    const input = page.getByLabel('Search status', { exact: true })
    await input.fill('nothing matches')
    await expect(page.getByRole('option')).toHaveCount(0)
    await expect(page.getByText('No options match your search.')).toBeVisible()
    await input.fill('pUb')
    await expect(page.getByRole('option')).toHaveText(['Published'])
    await page.getByRole('option', { name: 'Published' }).click()
    await expect(control).toHaveText('Published')

    await page.getByRole('button', { name: 'Change searchable' }).click()
    await control.click()
    await expect(page.getByLabel('Search status')).toHaveCount(0)
    await expect(page.getByRole('option')).toHaveCount(3)
    for (const label of ['Draft', 'In review', 'Published']) {
        await expect(
            page.getByRole('option', { name: label, exact: true }),
        ).toBeVisible()
    }
    await expect(
        page.getByRole('option', { name: 'Published' }),
    ).toHaveAttribute('aria-selected', 'true')
    await page.keyboard.press('Escape')
    await expect(control).toHaveText('Published')
})

test('a `Select` limits distinct choices, keeps the first enabled label and restores initial options after searching', async (context) => {
    const queries = []
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderSelect(
        context,
        async (route) => {
            const { query, startedAt } = route.request().postDataJSON()
            queries.push({ query, startedAt })
            if (query === 'slow') {
                await release.promise
            }

            return route.fulfill({
                json: [{ value: query, label: `Person ${query}` }],
            })
        },
        '/tuning',
    )
    const country = page.getByRole('combobox', { name: 'Country', exact: true })

    await expect(country).toHaveText('Sweden')
    await country.click()
    await expect(page.getByRole('option')).toHaveText(['France', 'Germany'])
    const countrySearch = page.getByLabel('Search country', { exact: true })
    await countrySearch.fill('swe')
    await expect(page.getByRole('option')).toHaveText([/^Sweden/])
    await expect(page.getByRole('option')).toHaveAttribute(
        'aria-selected',
        'true',
    )
    await countrySearch.fill('osterr')
    await expect(page.getByRole('option')).toHaveText(['Österreich'])
    await countrySearch.fill('foroyar')
    await expect(page.getByRole('option')).toHaveText(['Føroyar'])
    await page.keyboard.press('Escape')

    await page.getByRole('combobox', { name: 'Code', exact: true }).click()
    const codeSearch = page.getByLabel('Search code', { exact: true })
    await expect(
        page.getByRole('group', { name: 'Capitals' }).getByRole('option'),
    ).toHaveText(['ABC'])
    await codeSearch.fill('upper')
    await expect(page.getByRole('option')).toHaveText(['ABC'])
    await codeSearch.fill('ABC')
    await expect(page.getByRole('option')).toHaveText(['abc', 'ABC'])
    await page.keyboard.press('Escape')

    const owner = page.getByRole('combobox', { name: 'Owner', exact: true })
    await expect(owner).toHaveText('Grace Hopper')
    await owner.click()
    await expect(page.getByRole('option')).toHaveText(['Ada'])
    await expect(page.getByText('Start typing to search')).toHaveCount(0)
    const input = page.getByLabel('Search owner', { exact: true })
    const start = await page.evaluate(() => Date.now() + 1000)
    await page.clock.pauseAt(start)
    await input.fill('Gr')
    await page.clock.runFor(600)
    await expect(page.getByRole('option')).toHaveText(['Person Gr'])
    assert.deepEqual(queries, [{ query: 'Gr', startedAt: start + 600 }])
    for (const action of ['clear', 'switch to local']) {
        const pending = page.waitForRequest('**/search')
        await input.fill('slow')
        await page.clock.runFor(600)
        const request = await pending
        const aborted = page.waitForEvent(
            'requestfailed',
            (failed) => failed === request,
        )
        if (action === 'clear') {
            await input.clear()
            await expect(page.getByRole('option')).toHaveText(['Ada'])
            await page.clock.runFor(600)
            assert.deepEqual(
                queries.map(({ query }) => query),
                ['Gr', 'slow'],
            )
        } else {
            await input.press('F3')
        }
        await aborted
    }
    release.resolve()

    await input.fill('Ad')
    await expect(page.getByRole('option')).toHaveText(['Ada'])
    await input.press('F3')
    await page.clock.runFor(600)
    await expect(page.getByRole('option')).toHaveText(['Person Ad'])
    await input.press('F2')
    await expect(
        page.getByRole('button', { name: 'Remove Grace Hopper' }),
    ).toBeVisible()
    await owner.click()
    await expect(owner).toHaveValue('')
    await expect(page.getByRole('option')).toHaveText(['Ada'])
    await page.getByRole('option', { name: 'Ada' }).click()
    await expect(
        page.getByRole('button', { name: 'Remove Ada Lovelace' }),
    ).toBeVisible()
    await page.keyboard.press('Escape')
    await page.getByRole('button', { name: 'Mark Ada unavailable' }).click()
    await expect(
        page.getByRole('group', { name: 'ada', exact: true }),
    ).toHaveText('ada')
    await expect(
        page.getByRole('button', { name: 'Remove ada', exact: true }),
    ).toBeVisible()
})

test('a multiple `Select` filters, adds and removes chips, restores its placeholder, and resets', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const control = page.getByRole('combobox', { name: 'Topics', exact: true })
    const chips = page.getByRole('toolbar', { name: 'Topics', exact: true })

    await expect(
        chips.getByRole('button', { name: 'Remove Draft' }),
    ).toBeVisible()
    await expect(control).not.toHaveAttribute('placeholder', 'Choose topics')
    await control.fill('Pub')
    await expect(page.getByRole('option')).toHaveText(['Published'])
    await page.getByRole('option', { name: 'Published' }).click()
    await control.press('Escape')
    await expect(page.getByLabel('Multiple change')).toHaveText(
        '["draft","published"]',
    )
    await chips.getByRole('button', { name: 'Remove Draft' }).click()
    await expect(page.getByLabel('Multiple change')).toHaveText('["published"]')
    await chips.getByRole('button', { name: 'Remove Published' }).click()
    await expect(page.getByLabel('Multiple change')).toHaveText('[]')
    await expect(control).toHaveAttribute('placeholder', 'Choose topics')

    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await expect(
        chips.getByRole('button', { name: 'Remove Draft' }),
    ).toBeVisible()
    await expect(page.getByLabel('Multiple change')).toHaveText('["draft"]')
    await expect(control).not.toHaveAttribute('placeholder', 'Choose topics')
    await expect(page.getByLabel('Submission')).toHaveText('Not submitted')
})

test('a multiple `Select` at its `maxItems` disables the other options and says why until a choice is removed', async (context) => {
    const page = await renderSelect(context, undefined, '/max')
    const control = page.getByRole('combobox', { name: 'Labels', exact: true })
    const chips = page.getByRole('toolbar', { name: 'Labels', exact: true })
    const limit = page.getByRole('status').filter({ hasText: 'Only' })

    await control.click()
    await expect(page.getByRole('option', { name: 'Docs' })).toBeEnabled()
    await page.getByRole('option', { name: 'Design' }).click()
    await expect(page.getByRole('option', { name: 'Docs' })).toBeDisabled()
    await expect(page.getByRole('option', { name: 'Bug' })).toBeEnabled()
    await expect(limit).toHaveText('Only 2 can be selected.')
    // The fixture loads no theme CSS, so axe checks roles and names, not contrast.
    await page.addScriptTag({ content: axe.source })
    expect(
        await page.evaluate(async () => (await window.axe.run()).violations),
    ).toEqual([])

    await control.press('Escape')
    await chips.getByRole('button', { name: 'Remove Bug' }).click()
    await control.click()
    await expect(page.getByRole('option', { name: 'Docs' })).toBeEnabled()
    await expect(limit).toHaveCount(0)
    await control.press('Escape')

    const reviewers = page.getByRole('combobox', {
        name: 'Reviewers',
        exact: true,
    })
    await reviewers.click()
    await expect(page.getByRole('option', { name: 'Design' })).toBeDisabled()
    await expect(page.getByRole('status')).toContainText([
        'Pick up to 1 reviewer.',
    ])
    await reviewers.press('Escape')
    await page.getByRole('button', { name: 'Remove Bug' }).click()
    await reviewers.click()
    await expect(page.getByRole('option', { name: 'Design' })).toBeEnabled()
    await expect(page.getByRole('status')).not.toContainText([
        'Pick up to 1 reviewer.',
    ])
    await reviewers.press('Escape')

    const changeMode = page.getByRole('button', {
        name: 'Change reviewer selection mode',
    })
    await changeMode.click()
    await expect(reviewers).toHaveText('Bug')
    await changeMode.click()
    await reviewers.click()
    await expect(page.getByRole('option', { name: 'Bug' })).toHaveAttribute(
        'aria-selected',
        'true',
    )
    await expect(page.getByRole('option', { name: 'Design' })).toBeDisabled()
    await expect(page.getByRole('status')).toContainText([
        'Pick up to 1 reviewer.',
    ])
})

test('a server-supplied `maxItemsMessage` uses the fallback language of its translation', async (context) => {
    const page = await renderSelect(context, undefined, '/max-fallback')
    await page.getByRole('combobox', { name: 'Labels', exact: true }).click()
    await page.getByRole('option', { name: 'Design' }).click()
    await expect(page.getByText('At most 2 choices.')).toBeVisible()
})

test('selected options that become disabled retain labels and can be cleared or removed', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const single = page.getByRole('combobox', {
        name: 'Controlled status',
        exact: true,
    })
    const multiple = page.getByRole('combobox', {
        name: 'Controlled topics',
        exact: true,
    })
    const chips = page.getByRole('toolbar', {
        name: 'Controlled topics',
        exact: true,
    })

    await page
        .getByRole('button', { name: 'Change option eligibility' })
        .click()
    await expect(single).toHaveText('Published')
    await expect(
        chips.getByRole('button', { name: 'Remove Published' }),
    ).toBeVisible()
    await single.click()
    await expect(
        page.getByRole('option', { name: 'Published', exact: true }),
    ).toBeDisabled()
    await page.keyboard.press('Home')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await expect(single).toHaveText('Draft')

    await page
        .getByRole('button', { name: 'Replace controlled values' })
        .click()
    await expect(
        chips.getByRole('button', { name: 'Remove Published' }),
    ).toBeVisible()
    await chips.getByRole('button', { name: 'Remove Published' }).click()
    await expect(page.getByLabel('Controlled values')).toHaveText(
        JSON.stringify({ single: 'draft', multiple: ['draft'] }),
    )
    await chips.getByRole('button', { name: 'Remove Draft' }).click()
    await expect(multiple).toHaveAttribute(
        'placeholder',
        'Choose controlled topics',
    )
    await page
        .getByRole('button', { name: 'Clear controlled status', exact: true })
        .click()
    await expect(page.getByLabel('Controlled values')).toHaveText(
        JSON.stringify({ single: null, multiple: [] }),
    )
})

async function renderBoundSelect(context, example) {
    const page = await renderSelect(context, undefined, `/bound?${example}`)
    const url = 'http://select.test/bound'
    await page.route(url, (route) =>
        route.fulfill({ json: { result: null, outcome: 'halt' } }),
    )
    const button = page.getByRole('button', { name: 'Save', exact: true })
    async function save() {
        const response = page.waitForResponse(url)
        await button.click()
        const request = (await response).request().postDataJSON()
        await expect(button).toBeEnabled()
        return request.state
    }

    return { page, save }
}

test('a native select shows an unavailable key until the user clears it', async (context) => {
    const { page, save } = await renderBoundSelect(
        context,
        'blank&native&selected=missing',
    )
    const topics = page.getByRole('combobox', { name: 'Topics' })
    await expect(topics).toHaveValue('missing')
    await expect(topics.locator('option:checked')).toBeDisabled()
    await expect(topics.locator('option:checked')).toHaveText('missing')
    await topics.selectOption('')
    assert.equal((await save()).topics, null)
})

test('a `Select` in a section header submits the new mode even while the header is hidden', async (context) => {
    const { page, save } = await renderBoundSelect(context, 'header')
    const mode = page.getByRole('textbox', { name: 'Mode' })
    const display = page.getByRole('textbox', { name: 'Display' })
    const header = page.locator('section header')
    const control = header.getByRole('combobox', { name: 'Topics' })
    const choices = header.getByRole('button', { name: /^Remove / })

    await expect(choices.nth(0)).toHaveAccessibleName('Remove Published')
    await expect(choices.nth(1)).toHaveAccessibleName('Remove Draft')
    await display.fill('off')
    await expect(header).toHaveCount(0)
    await mode.fill('single')
    assert.equal((await save())['header.topics'], 'published')
    await display.fill('shown')
    await expect(control).toHaveText('Published')

    await display.fill('off')
    await expect(header).toHaveCount(0)
    await mode.fill('multiple')
    assert.deepEqual((await save())['header.topics'], ['published'])
    await display.fill('shown')
    await expect(choices).toHaveCount(1)

    await choices.click()
    await mode.fill('single')
    await expect(control).toHaveText('Choose topics')
    assert.equal((await save())['header.topics'], null)
    await mode.fill('multiple')
    await expect(choices).toHaveCount(0)
    assert.deepEqual((await save())['header.topics'], [])
})

test('editing a sibling leaves a withheld multiple selection untouched rather than clearing it', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            requests.push(route.request().postDataJSON())
            return route.fulfill({ json: { result: null, outcome: 'halt' } })
        },
        {
            state: { name: 'Ada', tags: null },
            component: [
                surfaceField('settings'),
                {
                    type: 'select',
                    key: 'settings.tags',
                    props: {
                        name: 'tags',
                        label: 'Tags',
                        disabled: true,
                        multiple: true,
                        searchable: true,
                        options: [],
                    },
                },
            ],
        },
    )
    await expect(page.getByRole('combobox', { name: 'Tags' })).toBeDisabled()
    await page.getByRole('textbox', { name: 'Member name' }).fill('Grace')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(1)
    assert.deepEqual(requests[0].state, { name: 'Grace', tags: null })
    assert.deepEqual(requests[0].updated, ['name'])
})

test('a disabled `Select` checks changed options when re-enabled', async (context) => {
    const { page, save } = await renderBoundSelect(context, 'header')
    const display = page.getByRole('textbox', { name: 'Display' })
    await display.fill('locked')
    await expect(page.getByRole('combobox', { name: 'Topics' })).toBeDisabled()
    assert.deepEqual((await save())['header.topics'], ['published', 'draft'])
    await display.fill('drafts')
    await expect(page.getByRole('button', { name: /^Remove / })).toHaveCount(1)
    assert.deepEqual((await save())['header.topics'], ['draft'])
})

test('a queued submit drops choices removed by a live `Select` render', async (context) => {
    const page = await renderSelect(context, undefined, '/bound?header&live')
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const requests = []
    const key = 'form.section.header.topics'
    await page.route('http://select.test/bound', async (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        if (request.method === 'submit') {
            return route.fulfill({ json: { result: null, outcome: 'halt' } })
        }
        await release.promise
        const topics = {
            type: 'select',
            key,
            props: {
                name: 'header.topics',
                label: 'Topics',
                multiple: true,
                options: [{ value: 'draft', label: 'Draft' }],
            },
        }

        return route.fulfill({
            json: { result: null, nodes: { [key]: topics } },
        })
    })

    const display = page.getByRole('textbox', { name: 'Display' })
    await display.fill('restricted')
    await display.blur()
    await expect.poll(() => requests.length).toBe(1)
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(save).toBeDisabled()
    release.resolve()
    await expect(save).toBeEnabled()
    await expect(page.getByRole('button', { name: /^Remove / })).toHaveCount(1)
    assert.equal(requests.length, 2)
    assert.deepEqual(requests[1].state['header.topics'], ['draft'])
    assert.deepEqual(requests[1].updated, ['header.topics'])
    assert.deepEqual(requests[1].old['header.topics'], ['published', 'draft'])
})

test('a queued submit keeps a `Select` choice made after a live request was sent', async (context) => {
    const page = await renderSelect(
        context,
        undefined,
        '/bound?blank&debounced',
    )
    await page.clock.install()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const requests = []
    await page.route('http://select.test/bound', async (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        if (request.method === 'submit') {
            return route.fulfill({ json: { result: null, outcome: 'halt' } })
        }

        await release.promise
        const topics = {
            type: 'select',
            key: 'form.topics',
            props: {
                name: 'topics',
                label: 'Topics',
                placeholder: 'Choose topics',
                native: false,
                options:
                    request.state.display === 'restricted'
                        ? [{ value: 'archived', label: 'Archived' }]
                        : [
                              { value: 'draft', label: 'Draft' },
                              {
                                  value: 'review',
                                  label: 'In review',
                                  disabled: true,
                              },
                              { value: 'published', label: 'Published' },
                          ],
            },
        }
        return route.fulfill({
            json: { result: null, nodes: { 'form.topics': topics } },
        })
    })

    const display = page.getByRole('textbox', { name: 'Display' })
    await display.fill('restricted')
    await page.clock.fastForward(60_000)
    await expect.poll(() => requests.length).toBe(1)
    await display.fill('shown')
    const topics = page.getByRole('combobox', { name: 'Topics' })
    await topics.click()
    await page.getByRole('option', { name: 'Published' }).click()
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(save).toBeDisabled()
    release.resolve()
    await expect(save).toBeEnabled()
    assert.deepEqual(
        requests.map((request) => request.method),
        ['afterStateUpdated', 'submit'],
    )
    assert.equal(requests[1].state.display, 'shown')
    assert.equal(requests[1].state.topics, 'published')
    assert.deepEqual(requests[1].updated, ['display', 'topics'])
    await expect(topics).toHaveText('Published')

    // The next response restores the original options. A choice from the stale list no longer fits.
    await topics.click()
    await page.getByRole('option', { name: 'Archived' }).click()
    await display.fill('all')
    await page.clock.fastForward(60_000)
    await expect(topics).toHaveText('Choose topics')
    await save.click()
    await expect(save).toBeEnabled()
    assert.equal(requests.at(-1).state.topics, null)
    assert.deepEqual(requests.at(-1).updated, ['topics'])
})

test('hidden selects inside a custom layout leave visible fields at the same paths alone', async (context) => {
    const { page, save } = await renderBoundSelect(context, 'aliases')
    const topics = page.getByRole('combobox', { name: 'Topics', exact: true })
    for (const label of ['Published', 'Draft']) {
        await topics.fill(label)
        await page.getByRole('option', { name: label, exact: true }).click()
        await topics.press('Escape')
    }
    const display = page.getByRole('textbox', { name: 'Display' })
    await display.fill('shown')

    const state = await save()
    assert.deepEqual(state.topics, ['published', 'draft'])
    assert.equal(state.mode, 'multiple')

    await display.fill('closed')
    await display.fill('away')
    await expect(page.getByRole('combobox')).toHaveCount(0)
    await display.fill('shown')
    await expect(page.getByRole('button', { name: /^Remove / })).toHaveCount(2)
    assert.deepEqual((await save()).topics, ['published', 'draft'])

    await display.fill('both')
    await expect(
        page.getByRole('combobox', { name: 'Alternate topics' }),
    ).toBeVisible()
    assert.deepEqual((await save()).topics, ['published', 'draft'])
    await page
        .getByRole('textbox', { name: 'Mode', exact: true })
        .fill('single')
    assert.equal((await save()).topics, 'published')
    await display.fill('shown')
    await page
        .getByRole('textbox', { name: 'Mode', exact: true })
        .fill('multiple')

    await display.fill('off')
    await expect(
        page.getByRole('combobox', { name: 'Alternate topics' }),
    ).toHaveText('Published')
    assert.equal((await save()).topics, 'published')
    await display.fill('shown')
    assert.deepEqual((await save()).topics, ['published'])
})

test('switching an empty scalar `Select` to multiple submits no blank option', async (context) => {
    const { page, save } = await renderBoundSelect(context, 'blank')
    await page.getByRole('textbox', { name: 'Mode' }).fill('multiple')
    await expect(page.getByRole('button', { name: /^Remove / })).toHaveCount(0)
    await expect(
        page.getByRole('combobox', { name: 'Topics' }),
    ).toHaveAttribute('placeholder', 'Choose topics')
    assert.deepEqual((await save()).topics, [])
})

test('controlled `Select` values follow user changes, replacement, and clearing for both selection modes', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const single = page.getByRole('combobox', {
        name: 'Controlled status',
        exact: true,
    })
    const multiple = page.getByRole('combobox', {
        name: 'Controlled topics',
        exact: true,
    })

    await expect(single).toHaveText('Published')
    await single.click()
    await page.getByRole('option', { name: 'Draft', exact: true }).click()
    await multiple.fill('Draft')
    await page.getByRole('option', { name: 'Draft', exact: true }).click()
    await multiple.press('Escape')
    await expect(page.getByLabel('Controlled values')).toHaveText(
        JSON.stringify({ single: 'draft', multiple: ['published', 'draft'] }),
    )

    await page
        .getByRole('button', { name: 'Replace controlled values' })
        .click()
    await expect(page.getByLabel('Controlled values')).toHaveText(
        JSON.stringify({ single: 'draft', multiple: ['draft', 'published'] }),
    )
    const chips = page.getByRole('toolbar', {
        name: 'Controlled topics',
        exact: true,
    })
    await expect(chips.getByRole('button')).toHaveCount(2)
    await expect(chips.getByRole('button').nth(0)).toHaveAccessibleName(
        'Remove Draft',
    )
    await expect(chips.getByRole('button').nth(1)).toHaveAccessibleName(
        'Remove Published',
    )
    await page.getByRole('button', { name: 'Clear controlled values' }).click()
    await expect(single).toHaveText('Choose controlled status')
    await expect(chips.getByRole('button')).toHaveCount(0)
    await expect(multiple).toHaveAttribute(
        'placeholder',
        'Choose controlled topics',
    )
    await expect(page.getByLabel('Controlled values')).toHaveText(
        JSON.stringify({ single: null, multiple: [] }),
    )
})

test('a single `Select` clears back to its placeholder, focuses its button, and leaves `required` to the form', async (context) => {
    const page = await renderSelect(context, undefined, '/messages')
    const control = page.getByRole('combobox', { name: 'Status', exact: true })
    const clear = page.getByRole('button', { name: 'Clear status' })

    await expect(control).toHaveText('Draft')
    await clear.click()
    await expect(control).toHaveText('Choose status')
    await expect(control).toBeFocused()
    await expect(page.getByLabel('Status value')).toHaveText('null')
    await expect(control).toHaveAttribute('aria-required', 'true')
    await expect(clear).toHaveCount(0)

    await control.click()
    await page.getByRole('option', { name: 'Published' }).click()
    await expect(clear).toBeVisible()

    await expect(
        page.getByRole('combobox', { name: 'Kept', exact: true }),
    ).toHaveText('Draft')
    await expect(page.getByRole('button', { name: /^Clear kept/ })).toHaveCount(
        0,
    )
    await expect(
        page.getByRole('button', { name: /^Clear translated topics/ }),
    ).toHaveCount(0)
})

test("a multiple `Select` that isn't searchable chooses from its list and removes badges, without a search input", async (context) => {
    const page = await renderSelect(context, undefined, '/plain')
    const control = page.getByRole('combobox', { name: 'Topics', exact: true })

    await expect(page.locator('input:not([type=hidden])')).toHaveCount(0)
    await expect(page.locator('.fi-badge')).toHaveText(['Draft'])
    await expect(
        page.locator('[data-test=topics].fi-select-input-value-badges-ctn'),
    ).toHaveCount(1)

    await control.click()
    await expect(page.getByRole('searchbox')).toHaveCount(0)
    await page.getByRole('option', { name: 'Published' }).click()
    await expect(page.getByLabel('Topics value')).toHaveText(
        '["draft","published"]',
    )
    await expect(page.getByText('Only 2 can be selected.')).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.locator('.fi-badge')).toHaveText(['Draft', 'Published'])

    await page
        .getByRole('button', { name: 'Remove Draft', exact: true })
        .click()
    await expect(page.getByLabel('Topics value')).toHaveText('["published"]')
    await expect(page.locator('.fi-badge')).toHaveText(['Published'])
})

test('an uncontrolled multiple `Select` keeps edits across searchable changes', async (context) => {
    const page = await renderSelect(context, undefined, '/plain')
    const toggle = page.getByRole('button', { name: 'Toggle search' })
    await page.getByRole('combobox').click()
    await page.getByRole('option', { name: 'Published' }).click()
    await page.keyboard.press('Escape')
    await toggle.click()
    await expect(page.locator('.fi-badge')).toHaveText(['Draft', 'Published'])
    await page.getByRole('button', { name: 'Remove Draft' }).click()
    await toggle.click()
    await expect(page.locator('.fi-badge')).toHaveText(['Published'])
})

test('a multiple `Select` can deselect options while still over a lowered `maxItems`', async (context) => {
    const page = await renderSelect(context, undefined, '/plain')
    await page.getByRole('button', { name: 'Allow three' }).click()
    await page.getByRole('combobox').click()
    await page.getByRole('option', { name: 'Published' }).click()
    await page.getByRole('option', { name: 'Archived' }).click()
    await page.keyboard.press('Escape')
    await page.getByRole('button', { name: 'Allow one' }).click()
    await page.getByRole('combobox').click()
    const draft = page.getByRole('option', { name: 'Draft' })
    await draft.click()
    await expect(page.getByLabel('Topics value')).toHaveText(
        '["published","archived"]',
    )
    await expect(draft).toBeDisabled()
})

test('a `Select` without options says so instead of reporting no search matches, and uses its own messages', async (context) => {
    const page = await renderSelect(context, undefined, '/messages')

    await page.getByRole('combobox', { name: 'Empty', exact: true }).click()
    await expect(page.getByText('No options available.')).toBeVisible()
    await page.keyboard.press('Escape')

    await page
        .getByRole('combobox', { name: 'Translated empty', exact: true })
        .click()
    await expect(page.getByText('Brak opcji.')).toBeVisible()
    await page.keyboard.press('Escape')

    await page
        .getByRole('combobox', { name: 'Translated status', exact: true })
        .click()
    const input = page.getByLabel('Search translated status', { exact: true })
    await expect(input).toHaveAttribute('placeholder', 'Search…')
    await input.fill('nothing matches')
    await expect(page.getByText('Nic nie pasuje.')).toBeVisible()
    await page.keyboard.press('Escape')

    await expect(
        page.getByRole('button', { name: 'Clear translated status' }),
    ).toBeVisible()
    await expect(
        page
            .getByRole('toolbar', { name: 'Translated topics', exact: true })
            .getByRole('button', { name: 'Remove Draft' }),
    ).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Remove Premium ($$)', exact: true }),
    ).toBeVisible()
})

test('`Select` submits values under their field names, excludes disabled fields, and retains their values when re-enabled', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const single = page.getByRole('combobox', { name: 'Status', exact: true })
    const multiple = page.getByRole('combobox', { name: 'Topics', exact: true })

    await single.click()
    await page.getByRole('option', { name: 'Published' }).click()
    await multiple.fill('Published')
    await page.getByRole('option', { name: 'Published' }).click()
    await multiple.press('Escape')
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    const expected = JSON.stringify([
        ['status', 'published'],
        ['topics', 'draft'],
        ['topics', 'published'],
        ['controlledStatus', 'published'],
        ['controlledTopics', 'published'],
    ])
    await expect(page.getByLabel('Submission')).toHaveText(expected)

    await page.getByRole('button', { name: 'Change disabled' }).click()
    for (const control of await page.getByRole('combobox').all()) {
        await expect(control).toBeDisabled()
    }
    for (const remove of await page
        .getByRole('button', { name: /^Remove / })
        .all()) {
        await expect(remove).toBeDisabled()
    }
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    await expect(page.getByLabel('Submission')).toHaveText('[]')

    await page.getByRole('button', { name: 'Change disabled' }).click()
    await expect(single).toBeEnabled()
    await expect(multiple).toBeEnabled()
    await expect(single).toHaveText('Published')
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    await expect(page.getByLabel('Submission')).toHaveText(expected)
})

test('a required `Select` blocks empty submission, and initially empty selects reset to their placeholders', async (context) => {
    const page = await renderSelect(context, undefined, '/local?empty')
    const single = page.getByRole('combobox', { name: 'Status', exact: true })
    const multiple = page.getByRole('combobox', { name: 'Topics', exact: true })

    await expect(single).toHaveText('Choose status')
    await expect(multiple).toHaveAttribute('placeholder', 'Choose topics')
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    await expect(page.getByLabel('Submission')).toHaveText('Not submitted')
    await single.click()
    await page.getByRole('option', { name: 'Published' }).click()
    await multiple.fill('Draft')
    await page.getByRole('option', { name: 'Draft', exact: true }).click()
    await multiple.press('Escape')
    await page.getByRole('button', { name: 'Submit', exact: true }).click()
    await expect(page.getByLabel('Submission')).toHaveText(
        JSON.stringify([
            ['status', 'published'],
            ['topics', 'draft'],
            ['controlledStatus', 'published'],
            ['controlledTopics', 'published'],
        ]),
    )

    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await expect(single).toHaveText('Choose status')
    await expect(multiple).toHaveAttribute('placeholder', 'Choose topics')
    await expect(page.getByLabel('Single change')).toHaveText('null')
    await expect(page.getByLabel('Multiple change')).toHaveText('[]')
})

test('`Select` connects its label, helper text, required state, and changing validation error to the control', async (context) => {
    const page = await renderSelect(context, undefined, '/local')
    const control = page.getByLabel('Status', { exact: true })

    await expect(control).toHaveAttribute('id', 'status')
    await expect(control).toHaveAttribute('aria-required', 'true')
    await expect(control).toHaveAccessibleDescription(
        'Choose the publication status.',
    )
    await page.getByRole('button', { name: 'Change error' }).click()
    await expect(control).toHaveAttribute('aria-invalid', 'true')
    await expect(control).toHaveAccessibleDescription(
        'Choose the publication status. Choose a valid status.',
    )
    await page.getByRole('button', { name: 'Change error' }).click()
    await expect(control).not.toHaveAttribute('aria-invalid', 'true')
    await expect(control).toHaveAccessibleDescription(
        'Choose the publication status.',
    )
    await expect(control).toHaveText('Draft')
})

test('a `Select` keeps English plural rules for its English fallback on a non-English page', async (context) => {
    const page = await renderSelect(
        context,
        (route) =>
            route.fulfill({
                json: Array.from({ length: 21 }, (_, index) => ({
                    value: String(index),
                    label: `Person ${index}`,
                })),
            }),
        '/fallback',
    )
    await page.getByRole('combobox', { name: 'Owner', exact: true }).click()
    await page.getByLabel('Search owner', { exact: true }).fill('person')
    await page.clock.runFor(350)
    await expect(
        page.getByRole('status').filter({ hasText: /^21 results?$/ }),
    ).toHaveText('21 results')
})

for (const change of ['query', 'source']) {
    test(`a late second page cannot extend a new ${change} or remove an existing choice`, async (context) => {
        const release = Promise.withResolvers()
        context.after(() => release.resolve())
        const page = await renderSelect(
            context,
            async (route) => {
                const { query, page: number } = route.request().postDataJSON()
                if (number === 2) await release.promise

                return route.fulfill({
                    json: {
                        options: [
                            { value: query + number, label: query + number },
                        ],
                        hasMore: query === 'Old' && number === 1,
                    },
                })
            },
            '/pages',
        )
        const input = page.getByRole('combobox', {
            name: 'Reviewers',
            exact: true,
        })
        await input.click()
        await page.getByRole('option', { name: 'Initial' }).click()
        const next = page.waitForRequest(
            (request) =>
                request.url().endsWith('/search') &&
                request.postDataJSON().page === 2,
        )
        await input.fill('Old')
        await next
        await expect(
            page.getByRole('status').filter({ hasText: 'Searching...' }),
        ).toBeVisible()
        const cancelled = page.waitForEvent(
            'requestfailed',
            (request) =>
                request.url().endsWith('/search') &&
                request.postDataJSON().page === 2,
        )
        if (change === 'query') {
            await input.fill('New')
        } else {
            // Simulate an external source change without moving focus out of the open picker.
            await page
                .getByRole('button', { name: 'Switch team' })
                .dispatchEvent('click')
        }
        await cancelled
        const expected = change === 'query' ? 'New1' : 'Team Old1'
        await expect(page.getByRole('option')).toHaveText([expected])
        release.resolve()
        await page.clock.runFor(100)
        await expect(page.getByRole('option')).toHaveText([expected])
        await expect(
            page.getByRole('button', { name: 'Remove Initial' }),
        ).toBeVisible()
    })
}

test('empty or repeated pages let users continue without requesting pages indefinitely', async (context) => {
    const requests = []
    const page = await renderSelect(
        context,
        (route) => {
            const { page: number } = route.request().postDataJSON()
            requests.push(number)
            const label = [null, 'One', null, 'One', 'Two'][number - 1]
            return route.fulfill({
                json: {
                    options: label ? [{ value: label, label }] : [],
                    hasMore: number < 5,
                },
            })
        },
        '/pages',
    )
    const input = page.getByRole('combobox', { name: 'Reviewers', exact: true })
    await input.click()
    await input.fill('Example')
    const proceed = page.getByRole('button', { name: 'Continue' })
    await expect(proceed).toBeVisible()
    assert.deepEqual(requests, [1])
    await input.press('PageDown')
    await expect(page.getByRole('option')).toHaveText(['One'])
    await proceed.click()
    await expect.poll(() => requests.length).toBe(4)
    await proceed.click()
    await expect(page.getByRole('option')).toHaveText(['One', 'Two'])
    assert.deepEqual(requests, [1, 2, 3, 4, 5])
})

test('a full multiple select can still reach its chosen option on a later page', async (context) => {
    const page = await renderSelect(
        context,
        (route) => {
            const { page: number } = route.request().postDataJSON()
            const options =
                number === 1
                    ? Array.from({ length: 30 }, (_, index) => ({
                          value: String(index),
                          label: `Other ${index}`,
                      }))
                    : [{ value: 'initial', label: 'Initial' }]
            return route.fulfill({ json: { options, hasMore: number === 1 } })
        },
        '/pages',
    )
    const input = page.getByRole('combobox', { name: 'Reviewers', exact: true })
    await input.click()
    await page.getByRole('option', { name: 'Initial' }).click()
    await input.fill('Example')
    await expect(page.getByRole('option').first()).toHaveAttribute(
        'aria-setsize',
        '30',
    )
    await input.press('ArrowDown')
    await expect(page.getByRole('option').first()).toHaveAttribute(
        'aria-setsize',
        '31',
    )
    await input.press('ArrowDown')
    await expect(page.getByRole('option', { name: 'Initial' })).toBeInViewport()
    await input.press('Enter')
    await expect(page.getByLabel('Reviewers change')).toHaveText('[]')
})

async function changeMemberName(page) {
    // Simulate another field changing without taking focus from the open list.
    await page.getByLabel('Member name').evaluate((input) => {
        Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            'value',
        ).set.call(input, 'B')
        input.dispatchEvent(new Event('input', { bubbles: true }))
    })
}

test('changing a sibling invalidates a pending unpaginated search', async (context) => {
    const pending = Promise.withResolvers()
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const page = await renderRepeater(
        context,
        async (route) => {
            const { state, arguments: args } = route.request().postDataJSON()
            if (state.name === 'A') {
                pending.resolve()
                await release.promise
            }
            return route.fulfill({
                json: {
                    result: [
                        {
                            value: state.name,
                            label: `${state.name} ${args.search}`,
                        },
                    ],
                },
            })
        },
        {
            state: { name: 'A', project: null },
            component: [
                surfaceField('settings'),
                {
                    type: 'select',
                    key: 'settings.project',
                    props: {
                        name: 'project',
                        label: 'Project',
                        searchable: true,
                        searchesServer: true,
                        searchDebounce: 0,
                        options: [],
                    },
                },
            ],
        },
    )
    await page.getByRole('combobox', { name: 'Project', exact: true }).click()
    await page.getByLabel('Search project').fill('Atlas')
    await pending.promise
    const cancelled = page.waitForEvent(
        'requestfailed',
        (request) => request.method() === 'POST',
    )
    await changeMemberName(page)
    await cancelled
    release.resolve()
    await expect(page.getByRole('option')).toHaveText(['B Atlas'])
})

test('a form keeps the current page while choosing adjacent records, but reloads when another field changes', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const { arguments: args, state } = route.request().postDataJSON()
            requests.push([state.name, args.search, args.page, state.projects])
            const options = Array.from({ length: 30 }, (_, index) => {
                const value = `${state.name}-${args.page}-${index}`
                return { value, label: value }
            })
            return route.fulfill({
                json: { result: { options, hasMore: args.page < 3 } },
            })
        },
        {
            state: { name: 'A', projects: [] },
            component: [
                surfaceField('settings'),
                {
                    type: 'select',
                    key: 'settings.projects',
                    props: {
                        name: 'projects',
                        label: 'Projects',
                        multiple: true,
                        searchesServer: true,
                        searchesPages: true,
                        options: [],
                    },
                },
            ],
        },
    )
    await page.getByRole('combobox', { name: 'Projects', exact: true }).click()
    const list = page.getByRole('listbox')
    await expect(list.getByRole('option').first()).toHaveAttribute(
        'aria-setsize',
        '30',
    )
    await page.keyboard.press('End')
    await expect(
        list.getByRole('option', { name: 'A-2-0', exact: true }),
    ).toBeAttached()
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    for (const label of ['A-2-0', 'A-2-1']) {
        await expect(
            page.getByRole('button', { name: `Remove ${label}` }),
        ).toBeVisible()
    }
    await page.keyboard.press('End')
    await expect(list.getByRole('option').first()).toHaveAttribute(
        'aria-setsize',
        '90',
    )
    await changeMemberName(page)
    await expect(list.getByRole('option').first()).toHaveText('B-1-0')
    assert.deepEqual(requests, [
        ['A', null, 1, []],
        ['A', null, 2, []],
        ['A', null, 3, []],
        ['B', null, 1, ['A-2-0', 'A-2-1']],
    ])
})

test('a non-searchable options callback keeps every choice in an ordinary list', async (context) => {
    const page = await renderSelect(
        context,
        (route) =>
            route.fulfill({
                json: Array.from({ length: 51 }, (_, index) => ({
                    value: String(index),
                    label: `Project ${index + 1}`,
                })),
            }),
        '/pages?browse',
    )
    const owner = page.getByRole('combobox', { name: 'Owner', exact: true })
    await owner.click()
    await expect(page.getByRole('option').first()).toHaveAttribute(
        'aria-setsize',
        '51',
    )
    await expect(owner).not.toBeFocused()
    await page.keyboard.press('End')
    await expect(
        page.getByRole('option', { name: 'Project 51' }),
    ).toBeInViewport()
    await page.keyboard.press('Enter')
    await expect(owner).toHaveText('Project 51')
})

for (const multiple of [false, true]) {
    test(`a ${multiple ? 'multiple' : 'single'} select browses later pages without a search input`, async (context) => {
        const requests = []
        const page = await renderSelect(
            context,
            (route) => {
                const { query, page: number } = route.request().postDataJSON()
                requests.push([query, number])
                const options = Array.from({ length: 30 }, (_, index) => ({
                    value: `${number}-${index}`,
                    label: `Choice ${number}-${index}`,
                }))
                return route.fulfill({
                    json: { options, hasMore: number === 1 },
                })
            },
            '/pages?browse',
        )
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })
        await expect(control).toBeVisible()
        assert.deepEqual(requests, [])
        await control.click()
        await expect(page.getByPlaceholder('Search…')).toHaveCount(0)
        const list = page.getByRole('listbox')
        await expect(list.getByRole('option').first()).toHaveAttribute(
            'aria-setsize',
            '30',
        )
        const choice = list.getByRole('option', {
            name: 'Choice 2-0',
            exact: true,
        })
        if (multiple) {
            await list.evaluate((element) => {
                element.scrollTop = element.scrollHeight
            })
            await choice.click()
        } else {
            await expect(control).not.toBeFocused()
            await page.keyboard.press('End')
            await expect(choice).toBeAttached()
            await page.keyboard.press('ArrowDown')
            await expect(choice).toBeInViewport()
            await page.keyboard.press('Enter')
        }
        await expect(
            page.getByLabel(multiple ? 'Reviewers change' : 'Owner change'),
        ).toHaveText(multiple ? '["2-0"]' : '"2-0"')
        assert.deepEqual(requests, [
            [null, 1],
            [null, 2],
        ])
    })

    test(`a paginated ${multiple ? 'multiple' : 'single'} select can navigate past disabled pages`, async (context) => {
        const page = await renderSelect(
            context,
            (route) => {
                const { page: number } = route.request().postDataJSON()
                const options = Array.from({ length: 30 }, (_, index) => ({
                    value: `${number}-${index}`,
                    label: `Choice ${number}-${index}`,
                    disabled: number === 1 || index > 0,
                }))
                return route.fulfill({ json: { options, hasMore: number < 3 } })
            },
            '/pages',
        )
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })
        await control.click()
        const input = multiple
            ? control
            : page.getByLabel('Search owner', { exact: true })
        await input.fill('Choice')
        const first = page.getByRole('option').first()
        await expect(first).toHaveAttribute('aria-setsize', '30')
        await input.press('ArrowDown')
        await expect(first).toHaveAttribute('aria-setsize', '60')
        // The single select highlights the first enabled match automatically.
        if (multiple) await page.keyboard.press('ArrowDown')
        await expect(
            page.getByRole('option', { name: 'Choice 2-0' }),
        ).toBeInViewport()
        await page.keyboard.press('ArrowDown')
        await expect(first).toHaveAttribute('aria-setsize', '90')
        await page.keyboard.press('ArrowDown')
        await expect(
            page.getByRole('option', { name: 'Choice 3-0' }),
        ).toBeInViewport()
    })

    test(`a paginated ${multiple ? 'multiple' : 'single'} select loads more by keyboard and scroll and only renders nearby choices`, async (context) => {
        const requests = []
        const page = await renderSelect(
            context,
            (route) => {
                const { page: number } = route.request().postDataJSON()
                requests.push(number)
                const options = Array.from({ length: 50 }, (_, index) => {
                    const value = String((number - 1) * 50 + index + 1)
                    return { value, label: `Project ${value}` }
                })
                return route.fulfill({
                    json: {
                        options: [{ label: 'Projects', options }],
                        hasMore: number < 3,
                    },
                })
            },
            '/pages',
        )
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })
        await control.click()
        const input = multiple
            ? control
            : page.getByLabel('Search owner', { exact: true })
        await input.fill('Project')
        const list = page.getByRole('listbox')
        const options = list.getByRole('option')
        await expect(options.first()).toHaveAttribute('aria-setsize', '50')
        assert.ok((await options.count()) < 25)
        for (let index = 0; index < 48; index++) {
            await page.keyboard.press('ArrowDown')
        }
        await expect(options.first()).toHaveAttribute('aria-setsize', '100')
        for (let index = 0; index < 3; index++) {
            await page.keyboard.press('ArrowDown')
        }
        await expect(
            list.getByRole('option', { name: 'Project 51' }),
        ).toBeInViewport()
        await list.evaluate((element) => {
            element.scrollTop = element.scrollHeight
        })
        await expect(options.first()).toHaveAttribute('aria-setsize', '150')
        await expect(
            list.getByRole('option', { name: 'Project 100' }),
        ).toBeInViewport()
        await list.evaluate((element) => {
            element.scrollTop = element.scrollHeight
        })
        const last = list.getByRole('option', { name: 'Project 150' })
        await expect(last).toHaveAttribute('aria-posinset', '150')
        await expect(last).toBeInViewport()
        assert.ok((await options.count()) < 25)
        await last.click()
        await expect(
            page.getByLabel(multiple ? 'Reviewers change' : 'Owner change'),
        ).toHaveText(multiple ? '["150"]' : '"150"')
        assert.deepEqual(requests, [1, 2, 3])
    })

    test(`paginated ${multiple ? 'multiple' : 'single'} search retries the same page and resets on edits`, async (context) => {
        const requests = []
        const page = await renderSelect(
            context,
            (route) => {
                const { query, page: number } = route.request().postDataJSON()
                requests.push([query, number])
                if (requests.length === 2 || requests.length === 4) {
                    return route.fulfill({ status: 503 })
                }

                return route.fulfill({
                    json: {
                        options: [
                            {
                                label: 'People',
                                options: [
                                    {
                                        value: `${query}${number}`,
                                        label: `${query} ${number}`,
                                    },
                                ],
                            },
                        ],
                        hasMore: number === 1,
                    },
                })
            },
            '/pages',
        )
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })
        await control.click()
        const input = multiple
            ? control
            : page.getByLabel('Search owner', { exact: true })
        const options = page.getByRole('option')
        const retry = page.getByRole('button', { name: 'Retry' })
        await input.fill('Ada')
        // A short page should fill the popup even when there's no scrollbar yet.
        await expect(retry).toBeVisible()
        await expect(
            page
                .getByRole('status')
                .filter({ hasText: 'Press Page Down to retry.' }),
        ).toBeVisible()
        await expect(options).toHaveText(['Ada 1'])
        await retry.click()
        await expect(input).toBeFocused()
        await expect(options).toHaveText(['Ada 1', 'Ada 2'])
        const announcement = page
            .getByRole('status')
            .filter({ hasText: 'End of results.' })
        await expect(announcement).toHaveText('2 results. End of results.')
        await expect(announcement).toHaveCSS('position', 'absolute')
        await expect(announcement).toHaveCSS('width', '1px')
        await input.fill('Ben')
        await expect(retry).toBeVisible()
        await expect(options).toHaveCount(0)
        await input.press('PageDown')
        await expect(options).toHaveText(['Ben 1', 'Ben 2'])
        if (multiple) {
            await options.last().click()
            await expect(input).toHaveValue('')
            await expect(
                page.getByRole('button', { name: 'Remove Ben 2' }),
            ).toBeVisible()
        }
        await input.fill('')
        await expect(options).toHaveText(['Initial'])
        assert.deepEqual(requests, [
            ['Ada', 1],
            ['Ada', 2],
            ['Ada', 2],
            ['Ben', 1],
            ['Ben', 1],
            ['Ben', 2],
        ])
    })

    test(`a remote ${multiple ? 'multiple' : 'single'} \`Select\` remembers chosen labels across searches`, async (context) => {
        const page = await renderSelect(
            context,
            (route) => {
                const { query } = route.request().postDataJSON()

                return route.fulfill({
                    json: [{ value: query, label: `Person ${query}` }],
                })
            },
            '/labels',
        )
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })

        if (!multiple) {
            await expect(control).toHaveText('Existing owner')
        }

        for (const query of ['Ada', 'Grace']) {
            await control.click()
            const input = multiple
                ? control
                : page.getByLabel('Search owner', { exact: true })
            await input.fill(query)
            await page.clock.runFor(350)
            await expect(page.getByRole('option')).toHaveText([
                `Person ${query}`,
            ])

            if (query === 'Grace') {
                if (multiple) {
                    await expect(
                        page.getByRole('button', { name: 'Remove Person Ada' }),
                    ).toBeVisible()
                } else {
                    await expect(control).toHaveText('Person Ada')
                }
            }

            await page.getByRole('option', { name: `Person ${query}` }).click()
            await control.press('Escape')
        }

        await expect(
            page.getByLabel(multiple ? 'Reviewers change' : 'Owner change'),
        ).toHaveText(multiple ? '["Ada","Grace"]' : '"Grace"')

        if (multiple) {
            await expect(
                page.getByRole('button', { name: 'Remove Person Grace' }),
            ).toBeVisible()
            await page
                .getByRole('button', { name: 'Remove Person Ada' })
                .click()
            await expect(page.getByLabel('Reviewers change')).toHaveText(
                '["Grace"]',
            )
        } else {
            await expect(control).toHaveText('Person Grace')
        }
    })

    test(
        `a remote ${multiple ? 'multiple' : 'single'} \`Select\` announces successful result counts without replacing loading, empty, or error messages`,
        { timeout: 15_000 },
        async (context) => {
            const pending = Promise.withResolvers()
            const release = Promise.withResolvers()
            context.after(() => release.resolve())
            const page = await renderSelect(context, async (route) => {
                const { query } = route.request().postDataJSON()

                if (query === 'one') {
                    pending.resolve()
                    await release.promise
                }

                return route.fulfill({
                    status: query === 'fail' ? 500 : 200,
                    json:
                        query === 'many'
                            ? [
                                  { value: 'ada', label: 'Ada Lovelace' },
                                  { value: 'grace', label: 'Grace Hopper' },
                              ]
                            : query === 'one'
                              ? [{ value: 'linus', label: 'Linus Torvalds' }]
                              : [],
                })
            })
            await addTheme(page)
            const control = page.getByRole('combobox', {
                name: multiple ? 'Reviewers' : 'Owner',
                exact: true,
            })
            await control.click()
            const input = multiple
                ? control
                : page.getByLabel('Search owner', { exact: true })
            const status = page
                .getByRole('status')
                .filter({ hasText: /^\d+ results?$/ })

            await input.fill('many')
            await page.clock.runFor(350)
            await expect(page.getByRole('option')).toHaveCount(2)
            await expect(status).toHaveText('2 results')
            await expect(status).toHaveAttribute('aria-live', 'polite')
            await expect(status).toHaveCSS('width', '1px')
            await expect(input).toBeFocused()

            await input.fill('one')
            await page.clock.runFor(350)
            await pending.promise
            await expect(
                page.getByRole('status').filter({ hasText: 'Searching...' }),
            ).toBeVisible()
            await expect(status).toHaveCount(0)
            release.resolve()
            await expect(page.getByRole('option')).toHaveCount(1)
            await expect(status).toHaveText('1 result')

            await input.fill('none')
            await page.clock.runFor(350)
            await expect(page.getByRole('option')).toHaveCount(0)
            await expect(
                page
                    .getByRole('status')
                    .filter({ hasText: 'No options match your search.' }),
            ).toBeVisible()
            await expect(status).toHaveCount(0)

            await input.fill('fail')
            await page.clock.runFor(350)
            await expect(
                page.getByRole('status').filter({
                    hasText: 'The search failed. Press Page Down to retry.',
                }),
            ).toBeVisible()
            await expect(status).toHaveCount(0)
        },
    )

    test(
        `a remote ${multiple ? 'multiple' : 'single'} \`Select\` shows its own messages and counts results in English`,
        { timeout: 15_000 },
        async (context) => {
            const release = Promise.withResolvers()
            context.after(() => release.resolve())
            const page = await renderSelect(
                context,
                async (route) => {
                    const { query } = route.request().postDataJSON()
                    const people = {
                        one: ['ada'],
                        two: ['ada', 'grace'],
                        five: ['ada', 'grace', 'linus', 'alan', 'barbara'],
                    }

                    if (query === 'slow') {
                        await release.promise
                    }

                    return route.fulfill({
                        status: query === 'fail' ? 500 : 200,
                        json: (people[query] ?? []).map((value) => ({
                            value,
                            label: value,
                        })),
                    })
                },
                '/translated',
            )
            const control = page.getByRole('combobox', {
                name: multiple ? 'Reviewers' : 'Owner',
                exact: true,
            })
            await control.click()
            const input = multiple
                ? control
                : page.getByLabel('Search owner', { exact: true })
            const status = page.getByRole('status')

            await expect(page.getByText('Zacznij pisać.')).toBeVisible()
            for (const [query, text] of [
                ['one', '1 result'],
                ['two', '2 results'],
                ['five', '5 results'],
            ]) {
                await input.fill(query)
                await page.clock.runFor(350)
                await expect(status.filter({ hasText: text })).toBeVisible()
            }

            await input.fill('slow')
            await page.clock.runFor(350)
            await expect(status.filter({ hasText: 'Szukam…' })).toBeVisible()
            release.resolve()
            await expect(
                status.filter({ hasText: 'Nic nie pasuje.' }),
            ).toBeVisible()

            await input.fill('fail')
            await page.clock.runFor(350)
            await expect(
                status.filter({
                    hasText: 'The search failed. Press Page Down to retry.',
                }),
            ).toBeVisible()
        },
    )

    test(`a remote ${multiple ? 'multiple' : 'single'} \`Select\` clears its search without requesting empty results`, async (context) => {
        const queries = []
        const page = await renderSelect(context, (route) => {
            const { query } = route.request().postDataJSON()
            queries.push(query)

            return route.fulfill({
                status: !query || query === 'fail' ? 422 : 200,
                json:
                    query === 'missing'
                        ? []
                        : [{ value: query, label: `Person ${query}` }],
            })
        })
        const control = page.getByRole('combobox', {
            name: multiple ? 'Reviewers' : 'Owner',
            exact: true,
        })
        await control.click()
        const input = multiple
            ? control
            : page.getByLabel('Search owner', { exact: true })

        for (const query of ['A', 'missing', 'fail', 'Grace']) {
            await input.fill(query)
            await page.clock.runFor(350)

            if (query === 'fail') {
                await expect(
                    page.getByRole('button', { name: 'Retry' }),
                ).toBeVisible()
            } else if (query === 'missing') {
                await expect(
                    page.getByText('No options match your search.'),
                ).toBeVisible()
                await expect(page.getByRole('option')).toHaveCount(0)
            } else {
                await expect(
                    page.getByRole('option', { name: `Person ${query}` }),
                ).toBeVisible()
            }

            await input.press('ControlOrMeta+A')
            await input.press('Backspace')
            await page.clock.runFor(350)
            await expect(page.getByText('Start typing to search')).toBeVisible()
            await expect(page.getByRole('option')).toHaveCount(0)
            await expect(
                page.getByRole('button', { name: 'Retry' }),
            ).toHaveCount(0)
        }

        assert.deepEqual(queries, ['A', 'missing', 'fail', 'Grace'])
    })

    test(
        `a remote ${multiple ? 'multiple' : 'single'} \`Select\` cancels a pending search when cleared`,
        { timeout: 15_000 },
        async (context) => {
            const pending = Promise.withResolvers()
            const release = Promise.withResolvers()
            const finished = Promise.withResolvers()
            context.after(() => release.resolve())
            const page = await renderSelect(context, async (route) => {
                const { query } = route.request().postDataJSON()

                if (query === 'Ada') {
                    pending.resolve()
                    await release.promise
                }

                await route.fulfill({
                    json: [{ value: query, label: `Person ${query}` }],
                })

                if (query === 'Ada') {
                    finished.resolve()
                }
            })
            const control = page.getByRole('combobox', {
                name: multiple ? 'Reviewers' : 'Owner',
                exact: true,
            })
            await control.click()
            const input = multiple
                ? control
                : page.getByLabel('Search owner', { exact: true })
            await input.fill('Ada')
            await page.clock.runFor(350)
            await pending.promise
            await expect(page.getByText('Searching...')).toBeVisible()

            const cancelled = page.waitForEvent('requestfailed', {
                predicate: (request) => request.url().endsWith('/search'),
            })
            await input.press('ControlOrMeta+A')
            await input.press('Backspace')
            await cancelled
            await expect(page.getByText('Start typing to search')).toBeVisible()
            await expect(page.getByText('Searching...')).toHaveCount(0)

            await input.fill('Grace')
            await page.clock.runFor(350)
            await expect(
                page.getByRole('option', { name: 'Person Grace' }),
            ).toBeVisible()
            release.resolve()
            await finished.promise
            await expect(page.getByRole('option')).toHaveText(['Person Grace'])
            await expect(
                page.getByText('The search failed. Try again.'),
            ).toHaveCount(0)
        },
    )
}
