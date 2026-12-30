import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const people = {
    triggerCharacter: '@',
    items: [
        { id: '0', label: 'Zoë' },
        { id: '01', label: 'Mara' },
    ],
    isSearchable: false,
    extraAttributes: { 'data-provider': 'people' },
    noOptionsMessage: 'No people',
    noSearchResultsMessage: 'Nobody found',
    searchPrompt: 'Find someone',
    searchingMessage: 'Finding people…',
}
const teams = {
    ...people,
    triggerCharacter: '#',
    isSearchable: true,
    items: [],
    extraAttributes: { class: 'team' },
}
const mention = (id, char) => ({ type: 'mention', attrs: { id, char } })
const tag = (id) => ({ type: 'mergeTag', attrs: { id } })

function post(content = [], settings = {}) {
    return {
        type: 'form',
        key: 'post',
        props: {
            state: {
                body: {
                    document: JSON.stringify({
                        type: 'doc',
                        content: [{ type: 'paragraph', content }],
                    }),
                },
            },
            submitActionLabel: 'Save',
        },
        schema: [
            {
                type: 'rich-editor',
                key: 'post.body',
                props: {
                    name: 'body',
                    label: 'Body',
                    toolbarButtons: [
                        ['mergeTags', 'customBlocks', 'codeBlock'],
                        ['undo', 'redo'],
                    ],
                    floatingToolbars: [],
                    linkProtocols: ['https'],
                    textColors: {},
                    mentions: [people, teams],
                    mergeTags: [
                        { id: 'owner', label: 'Full name' },
                        { id: 'date', label: 'Today' },
                    ],
                    noMergeTagSearchResultsMessage: {
                        plain: 'No tags',
                        html: '<strong>No tags</strong>',
                    },
                    ...settings,
                },
            },
        ],
    }
}

test('local suggestions use labels, keep exact IDs and leave Tab to the editor', async (context) => {
    const requests = []
    const page = await schemaPage(context, [post()], (request) => {
        requests.push(request)
        return { result: null }
    })
    const body = page.getByRole('textbox', { name: 'Body' })
    const peopleList = page.getByRole('listbox', { name: 'Mentions' })
    await body.pressSequentially('@')
    await expect(peopleList.getByRole('option')).toHaveText(['Zoë', 'Mara'])
    const status = page
        .getByRole('status')
        .filter({ hasText: '2 results shown.' })
    await expect(status).toHaveAttribute('aria-live', 'polite')
    await expect(status).toHaveCSS('position', 'absolute')
    await expect(status).toHaveCSS('clip-path', 'inset(50%)')
    await body.press('ArrowUp')
    await expect(peopleList.locator('[data-highlighted]')).toHaveText('Mara')
    await expect(body).toBeFocused()
    await checkAccessibility(page)
    await body.press('Enter')
    await expect(body.locator('[data-provider="people"]')).toHaveText('@Mara')
    await body.pressSequentially('@zoe')
    await peopleList.getByRole('option', { name: 'Zoë' }).click()
    await expect(body).toBeFocused()
    await expect(body.locator('[data-type="mention"]')).toHaveText([
        '@Mara',
        '@Zoë',
    ])
    await body.press('Backspace')
    await body.press('Backspace')
    await expect(body).toHaveText('@Mara')
    await body.pressSequentially('@xyz')
    await expect(page.getByText('Nobody found')).toBeVisible()
    await body.press('Escape')
    await expect(peopleList).toBeHidden()
    await body.pressSequentially(' @')
    await expect(peopleList).toBeVisible()
    await body.press('Tab')
    await expect(body).not.toBeFocused()
    await expect(body).toHaveText('@Mara @xyz @')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => requests.map(({ method }) => method))
        .toEqual(['submit'])
    expect(
        JSON.parse(requests[0].state.body.document).content[0].content[0],
    ).toEqual(mention('01', '@'))
})

test('merge tags support the panel, drag and drop, and `{{` suggestions', async (context) => {
    const page = await schemaPage(context, [
        post([{ type: 'text', text: 'Hello ' }], {
            activePanel: 'mergeTags',
            stickyPanels: true,
            autofocus: true,
            customBlocks: [
                {
                    label: '',
                    blocks: [{ id: 'hours', label: 'Hours', icon: null }],
                },
            ],
        }),
    ])
    const body = page.getByRole('textbox', { name: 'Body' })
    const button = (name) => page.getByRole('button', { name })
    const list = page.getByRole('listbox', { name: 'Merge tags' })
    const tags = body.locator('[data-type="mergeTag"]')
    await expect(body).toBeFocused()
    await body.press('End')
    await button('Full name').click()
    await expect(tags).toHaveText('Full name')
    await expect(body).toBeFocused()
    await button('Today').dragTo(body.locator('p'), {
        targetPosition: { x: 1, y: 5 },
    })
    await expect(tags).toHaveText(['Today', 'Full name'])
    await button('Blocks').click()
    await expect(button('Hours')).toBeFocused()
    await button('Merge tags').click()
    await expect(button('Full name')).toBeFocused()
    await page.keyboard.press('End')
    await expect(button('Today')).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await body.press('End')
    await body.pressSequentially(' {{fullname')
    await expect(list.getByRole('option')).toHaveText(['Full name'])
    await body.press('Enter')
    await expect(tags).toHaveCount(3)
    await body.press('Backspace')
    await body.press('Backspace')
    await expect(list.getByRole('option')).toHaveCount(2)
    await body.pressSequentially('owner')
    await expect(list.getByRole('option')).toHaveText(['Full name'])
    await body.press('x')
    await expect(page.locator('.fi-dropdown-header strong')).toHaveText(
        'No tags',
    )
})

test('only current remote results can be selected, and the provider resolves the display label', async (context) => {
    const pending = new Map()
    const requests = []
    const page = await schemaPage(
        context,
        [post([], { mentions: [teams, { ...people, items: [] }] })],
        ({ method, arguments: parameters }) => {
            requests.push({ method, parameters })
            if (method === 'getMentionLabelsForJs')
                return { result: { '#': { '01': 'Design' } } }
            return new Promise((resolve) =>
                pending.set(parameters.search, resolve),
            )
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const options = page.getByRole('option')
    await body.pressSequentially('@')
    await expect(page.getByText('No people')).toBeVisible()
    await body.pressSequentially(' #')
    await expect(page.getByText('Find someone')).toBeVisible()
    expect(requests).toEqual([])
    await body.press('d')
    await expect(page.getByText('Finding people…')).toBeVisible()
    await expect.poll(() => pending.has('d')).toBe(true)
    await body.press('e')
    await expect.poll(() => pending.has('de')).toBe(true)
    pending.get('de')({
        result: [
            { id: '3', label: 'Sales' },
            { id: '01', label: 'Art' },
        ],
    })
    await expect(options).toHaveText(['Sales', 'Art'])
    pending.get('d')({ result: [{ id: '0', label: 'Outdated' }] })
    await body.press('ArrowDown')
    await body.press('Enter')
    await expect(body.locator('.team')).toHaveText('#Design')
    expect(requests.at(-1)).toEqual({
        method: 'getMentionLabelsForJs',
        parameters: { mentions: [{ triggerCharacter: '#', id: '01' }] },
    })
    await body.pressSequentially('#z')
    await expect.poll(() => pending.has('z')).toBe(true)
    pending.get('z')({ result: [{ id: '1', label: 'Old' }] })
    await expect(options).toHaveText(['Old'])
    await body.press('z')
    await expect.poll(() => pending.has('zz')).toBe(true)
    await expect(options).toHaveCount(0)
    pending.get('zz')({ result: [] })
    await expect(page.getByText('Nobody found')).toBeVisible()
    await body.press('z')
    await expect.poll(() => pending.has('zzz')).toBe(true)
    pending.get('zzz')({ result: null })
    await expect(
        page.getByText('Could not load mentions. Try again.'),
    ).toBeVisible()
    await body.pressSequentially(' #x')
    await expect.poll(() => pending.has('x')).toBe(true)
    pending.get('x')({ result: [{ id: '1', label: 'Old' }] })
    await expect(options).toHaveText(['Old'])
    await body.press('y')
    await expect(page.getByText('Finding people…')).toBeVisible()
    await body.press('Enter')
    await expect(body.locator('.team')).toHaveCount(1)
    await expect(body).toContainText('#xy')
})

async function liveEditor(context, read) {
    const form = post([], { live: { debounce: 0, onBlur: false } })
    form.props.state.scope = 'initial'
    const updates = []
    const page = await schemaPage(context, [form], (request) => {
        if (request.method !== 'afterStateUpdated') return read(request)
        return new Promise((resolve) => updates.push(resolve))
    })
    const body = page.getByRole('textbox', { name: 'Body' })
    let revision = 0
    const refresh = async (settings = {}) => {
        await expect.poll(() => updates.length).toBeGreaterThan(0)
        const helperText = `Revision ${++revision}`
        const [field] = form.schema
        updates.shift()({
            result: null,
            state: { scope: helperText },
            schema: [
                {
                    ...field,
                    props: { ...field.props, ...settings, helperText },
                },
            ],
        })
        await expect(page.getByText(helperText)).toBeVisible()
        await expect(body).toBeFocused()
    }
    return { body, refresh, options: page.getByRole('option') }
}

for (const [trigger, labels, inserted] of [
    ['@', ['Zoë', 'Mara'], '@Mara'],
    ['{{', ['Full name', 'Today'], 'Today'],
]) {
    test(`a live render keeps the highlighted ${trigger} suggestion`, async (context) => {
        const { body, refresh, options } = await liveEditor(context)
        await body.pressSequentially(trigger)
        await expect(options).toHaveText(labels)
        await body.press('ArrowDown')
        await expect(options.last()).toHaveAttribute('aria-selected', 'true')
        await refresh()
        await expect(options).toHaveText(labels)
        await expect(options.last()).toHaveAttribute('aria-selected', 'true')
        await body.press('Enter')
        await expect(body).toHaveText(inserted)
    })
}

test('a live render replaces local choices and dismisses a removed trigger', async (context) => {
    const { body, refresh, options } = await liveEditor(context)
    await body.pressSequentially('@')
    await expect(options).toHaveText(['Zoë', 'Mara'])
    await refresh({
        mentions: [{ ...people, items: [{ id: '2', label: 'Kit' }] }],
    })
    await expect(options).toHaveText(['Kit'])
    await body.press('k')
    await refresh({ mentions: [teams] })
    await expect(body).not.toHaveAttribute('aria-controls')
    await body.press('Enter')
    await expect(body).toHaveText('@k')
})

test('a live render repeats the open remote query without exposing the old results', async (context) => {
    const searches = []
    const { body, refresh, options } = await liveEditor(context, (request) => {
        if (request.method === 'getMentionLabelsForJs')
            return { result: { '#': { 2: 'Current' } } }
        return new Promise((resolve) =>
            searches.push({
                resolve,
                query: request.arguments,
                scope: request.state.scope,
            }),
        )
    })
    await body.pressSequentially('#d')
    await expect.poll(() => searches.length).toBe(1)
    searches[0].resolve({ result: [{ id: '1', label: 'Previous' }] })
    await expect(options).toHaveText(['Previous'])
    await refresh()
    await expect(options).toHaveCount(0)
    await expect.poll(() => searches.length).toBe(2)
    expect(searches.map(({ scope }) => scope)).toEqual([
        'initial',
        'Revision 1',
    ])
    expect(searches[1].query).toEqual({ triggerCharacter: '#', search: 'd' })
    searches[1].resolve({ result: [{ id: '2', label: 'New' }] })
    await expect(options).toHaveText(['New'])
    await body.press('Enter')
    await expect(body).toHaveText('#Current')
})

test('a live render prevents Enter from choosing an old remote result during the refresh', async (context) => {
    const searches = []
    const { body, refresh, options } = await liveEditor(
        context,
        () => new Promise((resolve) => searches.push(resolve)),
    )
    await body.pressSequentially('#d')
    await expect.poll(() => searches.length).toBe(1)
    searches[0]({ result: [{ id: '1', label: 'Previous' }] })
    await expect(options).toHaveText(['Previous'])
    await refresh()
    await expect.poll(() => searches.length).toBe(2)
    await body.press('Enter')
    searches[1]({ result: [{ id: '2', label: 'New' }] })
    await expect(body).toHaveText('#d')
    await expect(body.locator('[data-type="mention"]')).toHaveCount(0)
})

test('empty mention labels remain empty locally, after a read and on a cache hit', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            post([mention('0', '@'), mention('1', '#'), mention('2', '#')], {
                mentions: [
                    { ...people, items: [{ id: '0', label: '' }] },
                    teams,
                ],
            }),
        ],
        ({ arguments: parameters }) => {
            requests.push(parameters.mentions)
            return { result: { '#': { 1: '', 2: 'Loaded' } } }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    await expect(body).toHaveText('@##Loaded')
    await body.press('End')
    await body.evaluate((editor) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData(
            'text/html',
            '<span data-type="mention" data-char="#" data-id="1">Ignore</span>',
        )
        editor.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    await expect(body).toHaveText('@##Loaded#')
    expect(requests).toHaveLength(1)
    expect(requests[0]).toHaveLength(2)
    expect(requests[0]).toEqual(
        expect.arrayContaining([
            { triggerCharacter: '#', id: '1' },
            { triggerCharacter: '#', id: '2' },
        ]),
    )
})

test('dynamic labels override local suggestions even without server search', async (context) => {
    const page = await schemaPage(
        context,
        [
            post([mention('0', '@'), mention('01', '@')], {
                mentions: [{ ...people, hasDynamicLabels: true }],
            }),
        ],
        () => ({ result: { '@': { 0: 'Current' } } }),
    )
    await expect(page.getByRole('textbox', { name: 'Body' })).toHaveText(
        '@Current@01',
    )
})

test('replacing providers updates the same editor and ignores late label reads', async (context) => {
    const form = post([mention('0', '#'), tag('date')])
    const refreshed = post([], {
        mentions: [{ ...people, triggerCharacter: '#' }],
        mergeTags: [{ id: 'date', label: 'Tomorrow' }],
    })
    let finish
    const page = await schemaPage(context, [form], ({ method, state }) => {
        if (method === 'getMentionLabelsForJs')
            return new Promise((resolve) => {
                finish = resolve
            })
        return { result: null, submitted: { state, schema: refreshed.schema } }
    })
    const body = page.getByRole('textbox', { name: 'Body' })
    await expect(body).toHaveText('#0Today')
    await expect.poll(() => !!finish).toBe(true)
    const editor = await body.elementHandle()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(body).toHaveText('#ZoëTomorrow')
    finish({ result: { '#': { 0: 'Outdated' } } })
    await body.press('End')
    await body.pressSequentially(' #')
    await expect(page.getByRole('option')).toHaveText(['Zoë', 'Mara'])
    await body.press('Enter')
    expect(await editor.textContent()).toBe('#ZoëTomorrow #Zoë ')
})

test('disabled editors batch distinct mention IDs per trigger and never borrow labels from another provider', async (context) => {
    const requests = []
    const content = [
        ...Array.from({ length: 100 }, (_, index) =>
            mention(String(index), '#'),
        ),
        mention('01', '#'),
        mention('01', '#'),
        mention('0', '@'),
        mention('1', '@'),
        mention('0', '!'),
        mention('constructor', '#'),
    ]
    const page = await schemaPage(
        context,
        [post(content, { disabled: true, activePanel: 'mergeTags' })],
        ({ arguments: parameters }) => {
            requests.push(parameters.mentions)
            return {
                result: {
                    '#': { 0: 'Zero', '01': 'Design', 1: 'Sales' },
                    '@': { 1: 'Ari' },
                },
            }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    await expect(body.locator('[data-id="01"]')).toHaveText([
        '#Design',
        '#Design',
    ])
    await expect(body.locator('[data-id="0"]')).toHaveText([
        '#Zero',
        '@Zoë',
        '!0',
    ])
    await expect(body.locator('[data-id="1"]')).toHaveText(['#Sales', '@Ari'])
    await expect(body.locator('[data-id="constructor"]')).toHaveText(
        '#constructor',
    )
    await expect(page.locator('.fi-fo-rich-editor button')).toHaveCount(0)
    expect(
        requests
            .map((batch) => batch.length)
            .sort((first, second) => second - first),
    ).toEqual([100, 3])
    expect(requests.flat().filter(({ id }) => id === '01')).toEqual([
        { id: '01', triggerCharacter: '#' },
    ])
})

test('pasted labels and URLs are ignored and link marks cannot wrap a mention', async (context) => {
    let saved
    const page = await schemaPage(context, [post()], ({ state }) => {
        saved = JSON.parse(state.body.document)
        return { result: null }
    })
    const body = page.getByRole('textbox', { name: 'Body' })
    await body.focus()
    await body.evaluate((editor) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData(
            'text/html',
            '<p><a href="https://example.org"><span data-type="mention" data-char="@" data-id="0" data-label="Forged">Forged</span></a><a href="https://example.org" data-type="mention" data-char="!" data-id="0">Forged</a><span data-type="mergeTag" data-id="date">Forged</span></p>',
        )
        editor.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    await expect(body).toHaveText('@Zoë!0Today')
    await expect(body.locator('a, [data-label]')).toHaveCount(0)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => saved?.content[0].content)
        .toEqual([mention('0', '@'), mention('0', '!'), tag('date')])
    await checkAccessibility(page)
})
