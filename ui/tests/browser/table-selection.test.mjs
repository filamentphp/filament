import { test } from 'node:test'
import { expect } from 'playwright/test'

import {
    modalButton,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'
import { socket } from './fixtures/socket.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const keys = ['9007199254740993', 'oak/2', 'pine:3', 'locked', 'cedar', 'birch']
const button = (key, label, extra = {}) => ({
    type: 'button',
    key,
    props: {
        label,
        bulk: true,
        action: { method: 'action', writing: true },
        ...extra,
    },
})
const archive = button('projects.toolbarActions.archive', 'Archive selected', {
    arguments: { reason: 'cleanup' },
})
const toolbar = (actions = [archive]) => ({
    type: 'slot',
    key: 'projects.toolbarActions',
    props: { slot: 'toolbarActions' },
    schema: [
        {
            type: 'action-group',
            key: 'projects.toolbarActions.group',
            props: { label: 'Bulk actions', trigger: 'button' },
            schema: actions,
        },
    ],
})

function fixture({ actions, cap, pageOnly, tabs, rowActions } = {}) {
    const requests = []
    let selected = new Set()
    let all = false
    let token = 0
    let expire = false
    let keep = false
    const render = (input = {}) => {
        if (!input.selection || expire) {
            selected = new Set()
            all = false
            expire = false
        }
        if (input.selectAll) {
            selected = new Set(keys.filter((key) => key !== 'locked'))
            all = true
        }
        if (cap === 1 && input.select?.length === 1) selected = new Set()
        for (const key of input.select ?? []) selected.add(key)
        for (const key of input.deselect ?? []) selected.delete(key)
        if (input.select || input.deselect || input.selectAll) token++
        const currentPage = input.page ?? 1
        const records = keys
            .slice((currentPage - 1) * 3, currentPage * 3)
            .map((key) => ({
                key,
                selectable: key !== 'locked',
                ...(selected.has(key) && { selected: true }),
                cells: [{ type: 'text-column', props: { state: key } }],
                ...(rowActions && {
                    recordActions: [
                        button(`projects.recordActions-${key}.touch`, 'Touch', {
                            bulk: false,
                        }),
                    ],
                }),
            }))
        return {
            columns: [{ name: 'name', label: 'Name', sortable: true }],
            records,
            filters: [
                {
                    type: 'text-input',
                    props: {
                        name: 'name',
                        label: 'Project name',
                        type: 'text',
                    },
                },
            ],
            appliedFilters: input.filters ?? {},
            sort: input.sort ?? null,
            direction: input.direction ?? 'asc',
            page: currentPage,
            perPage: 3,
            paginationPageOptions: [3],
            total: 6,
            hasRecordUrl: true,
            ...(tabs && {
                tabs: [{ key: 'all', label: 'All projects', hasBadge: true }],
                activeTab: 'all',
            }),
            ...(cap !== undefined && { maxSelectableRecords: cap }),
            ...(pageOnly && { selectsCurrentPageOnly: true }),
            ...(selected.size && {
                recordSelection: {
                    token: `snapshot-${token}`,
                    count: selected.size,
                    all,
                    excluded: all ? 5 - selected.size : 0,
                },
            }),
        }
    }
    const node = {
        type: 'table',
        key: 'projects',
        props: render(),
        schema: [toolbar(actions)],
    }
    const respond = (request) => {
        requests.push(request)
        if (request.method === 'getRecords')
            return { result: render(request.arguments) }
        if (request.method === 'prepareSurface')
            return {
                result: surfaceContent({ name: 'Archive' }, [surfaceField()]),
            }
        const result = {
            bulkResults: [...selected].map((key, index) => ({
                key,
                status: [
                    'completed',
                    'rejected',
                    'failed',
                    'unknown',
                    'unattempted',
                ][index % 5],
            })),
            deselectRecordsAfterCompletion: !keep,
        }
        if (request.method === 'applySurface')
            return {
                result: {
                    result,
                    submitted: {
                        state: request.arguments.request.state,
                        schema: [surfaceField()],
                    },
                    completion: { close: true },
                },
            }
        return { result }
    }
    return {
        node,
        respond,
        requests,
        token: () => `snapshot-${token}`,
        expire: () => {
            expire = true
        },
        keep: () => {
            keep = true
        },
    }
}

function liveFixture(options) {
    const example = fixture({ ...options, pageOnly: true })
    example.node.realtime = { channel: 'private-projects', scope: 'viewer' }
    let version = 0
    return {
        ...example,
        respond: (request) => {
            if (request.method === 'filament:refreshSubject') {
                example.requests.push(request)
                const node = structuredClone(example.node)
                node.props.extraAttributes = {
                    'data-refresh-version': String(++version),
                }
                return { result: node }
            }
            if (
                request.method === 'getRecords' &&
                !request.arguments.select &&
                !request.arguments.deselect &&
                !request.arguments.selectAll
            )
                example.expire()
            return example.respond(request)
        },
    }
}

function countedFixture(options) {
    const example = fixture({ ...options, tabs: true })
    example.node.realtime = { channel: 'private-projects', scope: 'viewer' }
    let counts = 0
    return {
        ...example,
        counts: () =>
            example.requests.filter(({ method }) => method === 'getTabBadges')
                .length,
        refreshes: () =>
            example.requests.filter(
                ({ method }) => method === 'filament:refreshSubject',
            ).length,
        respond: (request) => {
            if (request.method === 'getTabBadges') {
                example.requests.push(request)
                return { result: { all: String(5 + ++counts) } }
            }
            if (request.method === 'filament:authorizeRealtime')
                return { result: { auth: 'granted' } }
            if (request.method === 'filament:refreshSubject') {
                example.requests.push(request)
                return { result: structuredClone(example.node) }
            }
            return example.respond(request)
        },
    }
}

test('a live change refreshes tab counts without touching a frozen selection or announcing a clear', async (context) => {
    const example = countedFixture()
    const page = await schemaPage(
        context,
        [example.node],
        example.respond,
        socket,
    )
    const badge = page.locator('.fi-tabs-item .fi-badge')
    // Joining catches up on changes made since the page rendered.
    await expect(badge).toHaveText('7')
    await page.getByRole('checkbox', { name: 'Select current page' }).click()
    await page.getByRole('button', { name: 'Next', exact: true }).click()
    await page
        .getByRole('button', { name: 'Select all matching', exact: true })
        .click()
    await page
        .getByRole('checkbox', { name: 'Select record cedar', exact: true })
        .press('Space')
    const indicator = page.locator('.fi-ta-selection-indicator')
    await expect(indicator).toContainText(
        '4 records selected across all matching results (1 excluded)',
    )
    const token = example.token()
    const counts = example.counts()

    await page.evaluate(() => window.signalChange())
    await expect(badge).toHaveText('8')
    expect(example.counts()).toBe(counts + 1)
    const read = example.requests.findLast(
        ({ method }) => method === 'getRecords',
    )
    expect(read.arguments).toMatchObject({ selection: token, page: 2 })
    expect(read.arguments).not.toHaveProperty('selectAll')
    await expect(indicator).toContainText(
        '4 records selected across all matching results (1 excluded)',
    )
    await expect(
        page.locator('.fi-ta [role="status"][aria-live="polite"]'),
    ).not.toContainText('Selection cleared.')
})

test('polling a table also refreshes its tab counts', async (context) => {
    const example = countedFixture()
    delete example.node.realtime
    example.node.pollingInterval = 300
    const page = await schemaPage(context, [example.node], (request) =>
        request.method === 'filament:refresh'
            ? { result: structuredClone(example.node) }
            : example.respond(request),
    )
    const badge = page.locator('.fi-tabs-item .fi-badge')
    await expect(badge).toHaveText('6')
    await expect(badge).toHaveText('7')
    await expect(badge).toHaveText('8')
})

test('a row write and its live signal refresh the tab counts once', async (context) => {
    const example = countedFixture({ rowActions: true })
    const page = await schemaPage(
        context,
        [example.node],
        example.respond,
        socket,
    )
    await expect(page.locator('.fi-tabs-item .fi-badge')).toHaveText('7')
    await expect.poll(example.refreshes).toBe(1)
    // Let the join's reads settle before writing.
    await page.waitForTimeout(1200)
    const counts = example.counts()
    await page.route('http://filament.test/', async (route) => {
        const request = route.request().postDataJSON()
        if (request.method !== 'action') return route.fallback()
        await route.fulfill({ json: { result: null } })
        await page.evaluate(() => window.signalChange())
    })
    await page
        .getByRole('row', { name: /cedar|9007199254740993/ })
        .first()
        .getByRole('button', { name: 'Touch' })
        .click()
    await expect.poll(example.refreshes).toBe(2)
    await expect.poll(example.counts).toBe(counts + 1)
    await page.waitForTimeout(1500)
    expect(example.counts()).toBe(counts + 1)
})

test('table selection supports keyboard, mixed page state, cross-page snapshots, exclusions and clear', async (context) => {
    const example = fixture()
    const page = await schemaPage(context, [example.node], example.respond)
    await page.setViewportSize({ width: 1920, height: 1080 })
    const first = page.getByRole('checkbox', {
        name: `Select record ${keys[0]}`,
        exact: true,
    })
    const pageCheckbox = page.getByRole('checkbox', {
        name: 'Select current page',
    })
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toHaveCount(0)
    const originalHeader = await page.locator('thead').boundingBox()
    await first.press('Space')
    await expect(first).toBeChecked()
    await expect(first).toBeFocused()
    await expect(pageCheckbox).toHaveAttribute('aria-checked', 'mixed')
    expect((await page.locator('thead').boundingBox()).y).toBe(originalHeader.y)
    await expect(page.locator('.fi-ta-header-toolbar')).toHaveCount(1)
    const summary = await page
        .locator('.fi-ta-selection-indicator > span')
        .boundingBox()
    const bulk = await page
        .getByRole('button', { name: 'Bulk actions' })
        .boundingBox()
    expect(bulk.x).toBeGreaterThan(summary.x + summary.width)
    await pageCheckbox.press('Space')
    await expect(pageCheckbox).toBeChecked()
    expect(example.requests.at(-1).arguments.select).toEqual(keys.slice(0, 3))
    await page.getByRole('button', { name: 'Next', exact: true }).click()
    await expect(
        page.getByRole('checkbox', {
            name: 'Select record locked',
            exact: true,
        }),
    ).toBeDisabled()
    expect(example.requests.at(-1).arguments.selection).toBe('snapshot-2')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('select')
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '3 records selected across pages.',
    )
    await page
        .getByRole('button', { name: 'Select all matching', exact: true })
        .click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '5 records selected across all matching results',
    )
    await page
        .getByRole('checkbox', { name: 'Select record cedar', exact: true })
        .press('Space')
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '4 records selected across all matching results (1 excluded)',
    )
    await expect(pageCheckbox).toHaveAttribute('aria-checked', 'mixed')
    await page
        .getByRole('button', { name: 'Clear selection', exact: true })
        .click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected',
    )
    await expect(pageCheckbox).toBeFocused()
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selection')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selectAll')
    await checkAccessibility(page)
})

test('selection and bulk results translate counts and announcements without translating keys or action labels', async (context) => {
    const example = fixture({ cap: 5 })
    example.keep()
    const localization = {
        locale: 'ar',
        direction: 'rtl',
        translations: {
            'filament-tables::table.fields.bulk_select_page.label':
                'تحديد الصفحة',
            'filament-tables::table.fields.bulk_select_record.label':
                'تحديد :key',
            'filament-tables::table.selection_indicator.actions.deselect_all.label':
                'إلغاء التحديد',
            'filament-tables::table.selection_indicator.maximum':
                'الحد :count — :summary',
            'filament-tables::table.selection_indicator.selected_count_on_page':
                'لا سجلات|سجل واحد في الصفحة|سجلان في الصفحة|:count سجلات|:count سجلًا|:count سجل',
            'filament-tables::table.selection_indicator.selected_count':
                'لا سجلات|سجل واحد|سجلان|:count سجلات|:count سجلًا|:count سجل',
            'filament-tables::table.selection_indicator.announcements.changed':
                ':summary — :change',
            'filament-tables::table.selection_indicator.announcements.selected_record':
                'تم تحديد :key',
            'filament-tables::table.bulk_actions.feedback.incomplete':
                'اكتمل :completed من :count.',
            'filament-tables::table.bulk_actions.counts.completed':
                'مكتمل: :count',
            'filament-tables::table.bulk_actions.counts.rejected':
                'مرفوض: :count',
            'filament-tables::table.bulk_actions.separator': '، ',
            'filament-tables::table.bulk_actions.heading': 'النتائج: :summary',
            'filament-tables::table.bulk_actions.finished':
                'انتهى الإجراء: :summary',
            'filament-tables::table.bulk_actions.finished_and_cleared':
                'أُلغي التحديد بعد الإجراء: :summary',
            'filament-tables::table.bulk_actions.record': 'السجل :key (:KEY)',
            'filament-tables::table.bulk_actions.statuses.rejected': 'مرفوض',
            'oak/2': 'بلوط',
            'Archive selected': 'أرشفة المحدد',
        },
    }
    const page = await schemaPage(
        context,
        [example.node],
        example.respond,
        (page) =>
            page.addInitScript((localization) => {
                window.exampleLocalization = localization
            }, localization),
    )
    const announcement = page.locator(
        '.fi-ta [role="status"][aria-live="polite"]',
    )
    const summary = page.locator('.fi-ta-selection-indicator > span')
    await page.getByRole('checkbox', { name: `تحديد ${keys[0]}` }).click()
    await expect(summary).toHaveText('الحد 5 — سجل واحد في الصفحة')
    await page.getByRole('checkbox', { name: 'تحديد oak/2' }).click()
    await expect(summary).toHaveText('الحد 5 — سجلان في الصفحة')
    await expect(announcement).toHaveText('سجلان — تم تحديد oak/2')
    await expect(
        page.getByRole('checkbox', { name: 'تحديد الصفحة' }),
    ).toHaveAttribute('aria-checked', 'mixed')
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.getByText('اكتمل 1 من 2.', { exact: true })).toBeVisible()
    const results = page.locator('.fi-ta-bulk-results')
    await expect(results).toContainText('النتائج: مكتمل: 1، مرفوض: 1')
    await expect(results.locator('li').first()).toContainText(
        'السجل oak/2 (OAK/2)',
    )
    await expect(results.locator('.fi-badge').first()).toHaveText('مرفوض')
    await expect(announcement).toHaveText('انتهى الإجراء: مكتمل: 1، مرفوض: 1')
    await page.getByRole('button', { name: 'إلغاء التحديد' }).click()
    await expect(announcement).toHaveText(
        'أُلغي التحديد بعد الإجراء: مكتمل: 1، مرفوض: 1',
    )
})

test('only a successful tab switch clears and announces the selection, and bulk actions use the accepted tab', async (context) => {
    const example = fixture()
    const tabs = [
        { key: 'all', label: 'All' },
        { key: 'recent', label: 'Recent' },
    ]
    const node = {
        ...example.node,
        realtime: { channel: 'private-projects', scope: 'viewer' },
        props: { ...example.node.props, tabs, activeTab: 'all' },
    }
    let version = 0
    const page = await schemaPage(context, [node], (request) => {
        if (request.method === 'filament:refreshSubject') {
            const refreshed = structuredClone(node)
            refreshed.props.extraAttributes = {
                'data-refresh-version': String(++version),
            }
            return { result: refreshed }
        }
        const response = example.respond(request)
        if (request.method === 'getRecords') {
            response.result.tabs = tabs
            response.result.activeTab = request.arguments.tab
        }
        return response
    })
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '1',
    )
    const checkbox = page.getByRole('checkbox', { name: 'Select current page' })
    const recent = page.getByRole('button', { name: 'Recent' })
    const announcement = page.locator(
        '.fi-ta [role="status"][aria-live="polite"]',
    )
    await checkbox.press('Space')
    await expect(checkbox).toBeChecked()
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    await recent.press('Enter')
    const route = await pending.promise
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '2',
    )
    await route.fulfill({ status: 404 })
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await expect
        .poll(() => example.requests.at(-1).arguments)
        .toMatchObject({ tab: 'all', selection: 'snapshot-1' })
    await expect(checkbox).toBeChecked()
    await expect(announcement).not.toContainText('Selection cleared.')
    await recent.press('Enter')
    await expect(recent).toHaveAttribute('aria-pressed', 'true')
    await expect(checkbox).not.toBeChecked()
    await expect(announcement).toHaveText('Selection cleared.')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selection')
    await checkbox.press('Space')
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.locator('.fi-ta-bulk-results')).toBeVisible()
    expect(
        example.requests.find((request) => request.method === 'action').table
            .tab,
    ).toBe('recent')
})

test('a filtered export sends the applied table state without the bulk selection', async (context) => {
    const filtered = modalButton('projects.toolbarActions.export', {
        label: 'Export',
    })
    const example = fixture({ actions: [archive, filtered] })
    example.node.props.appliedFilters = { name: 'oak' }
    const searches = { search: 'Oak', columnSearches: { name: 'oak/2' } }
    Object.assign(example.node.props, searches)
    const page = await schemaPage(context, [example.node], (request) => {
        if (request.method === 'applySurface') {
            example.requests.push(request)
            return {
                result: {
                    result: null,
                    outcome: 'accepted',
                    requestId: 'export-1',
                },
            }
        }
        const response = example.respond(request)
        if (request.method === 'getRecords')
            Object.assign(response.result, searches)
        return response
    })
    const first = page.getByRole('checkbox', {
        name: `Select record ${keys[0]}`,
    })
    await first.click()
    await expect(first).toBeChecked()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Export' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Project')
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(
        page.getByRole('listitem', { name: 'Accepted', includeHidden: true }),
    ).toBeVisible()
    await expect(first).toBeChecked()
    for (const method of ['prepareSurface', 'applySurface']) {
        const request = example.requests.find((item) => item.method === method)
        expect(request.table).toMatchObject({
            component: 'projects',
            filters: { name: 'oak' },
            ...searches,
        })
        expect(request.table).not.toHaveProperty('selection')
    }
})

test('selection and bulk actions use applied searches even after a failed edit', async (context) => {
    const example = fixture()
    const searches = { search: 'Oak', columnSearches: { name: 'oak/2' } }
    const props = {
        ...searches,
        searchable: true,
        searchOnBlur: true,
        columns: [
            { ...example.node.props.columns[0], individuallySearchable: true },
        ],
    }
    Object.assign(example.node.props, props)
    const page = await schemaPage(context, [example.node], (request) => {
        const response = example.respond(request)
        if (request.method === 'getRecords')
            Object.assign(response.result, props)
        return response
    })
    await page.getByRole('button', { name: 'Select all matching' }).click()
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toBeVisible()
    expect(example.requests.at(-1).arguments).toMatchObject({
        ...searches,
        selectAll: true,
    })
    const search = page.getByRole('searchbox', { name: 'Search', exact: true })
    await page.route(
        'http://filament.test/',
        (route) => route.fulfill({ status: 500 }),
        { times: 1 },
    )
    await search.fill('Pine')
    await search.press('Enter')
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await expect(search).toHaveValue('Pine')
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.locator('.fi-ta-bulk-results')).toBeVisible()
    expect(
        example.requests.find((request) => request.method === 'action').table,
    ).toMatchObject({
        ...searches,
        selection: 'snapshot-1',
    })
})

test('a hidden ordinary action cannot keep an empty mixed toolbar visible', async (context) => {
    const hidden = {
        type: 'button',
        key: 'projects.toolbarActions.create',
        hidden: true,
        props: {},
    }
    const example = fixture({ actions: [hidden, archive] })
    example.node.props.filters = []
    const page = await schemaPage(context, [example.node], (request) => {
        const response = example.respond(request)
        response.result.filters = []
        return response
    })
    const header = page.locator('.fi-ta-header-ctn')
    await expect(page.getByRole('table')).toBeVisible()
    await expect(header).toHaveCount(0)
    await page.getByRole('checkbox', { name: 'Select record oak/2' }).click()
    await expect(
        header.getByRole('button', { name: 'Bulk actions' }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Clear selection' }).click()
    await expect(header).toHaveCount(0)
})

test('only visible bulk actions enable selection and empty bulk groups disappear without hiding ordinary actions', async (context) => {
    const ordinary = button(
        'projects.toolbarActions.create',
        'Create project',
        { bulk: undefined },
    )
    const hidden = { ...archive, hidden: true, props: {} }
    const example = fixture({ actions: [hidden, ordinary] })
    const page = await schemaPage(context, [example.node], example.respond)
    await expect(page.getByRole('checkbox')).toHaveCount(0)
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await expect(
        page.getByRole('menuitem', { name: 'Create project' }),
    ).toBeVisible()
    await expect(
        page.getByRole('menuitem', { name: 'Archive selected' }),
    ).toHaveCount(0)
})

test('bulk results keep server feedback, surface exceptions first and page through all keys until the next selection', async (context) => {
    const example = fixture()
    const page = await schemaPage(context, [example.node], (request) => {
        const response = example.respond(request)
        if (request.method !== 'action') return response
        return {
            outcome: 'partialSuccess',
            message: 'Archive skipped one locked project.',
            result: {
                bulkResults: Array.from({ length: 12 }, (_, index) => ({
                    key: String(index + 1),
                    status: index === 11 ? 'rejected' : 'completed',
                })),
                deselectRecordsAfterCompletion: true,
            },
        }
    })
    const checkbox = page.getByRole('checkbox', { name: 'Select current page' })
    await checkbox.click()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(
        page.getByText('Archive skipped one locked project.'),
    ).toBeVisible()
    const results = page.locator('.fi-ta-bulk-results')
    await expect(results).toContainText('11 completed, 1 rejected')
    const records = results.locator('.fi-ta-bulk-result-list li')
    await expect(records).toHaveCount(10)
    await expect(records.first()).toContainText('Record 12')
    const pagination = results.getByRole('navigation', {
        name: 'Bulk action results for projects',
    })
    await pagination.getByRole('button', { name: 'Next' }).press('Enter')
    await expect(pagination).toContainText('Page 2 of 2')
    await expect(records).toHaveCount(2)
    await expect(records.last()).toContainText('Record 11')
    await checkbox.click()
    await expect(results).toHaveCount(0)
})

test('a checkbox refusal refreshes an expired snapshot without replaying the change', async (context) => {
    const example = fixture()
    const page = await schemaPage(context, [example.node], example.respond)
    const first = page.getByRole('checkbox', {
        name: `Select record ${keys[0]}`,
    })
    const second = page.getByRole('checkbox', { name: 'Select record oak/2' })
    await first.click()
    await expect(first).toBeChecked()
    example.expire()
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
    await second.click()
    await expect(first).not.toBeChecked()
    await expect(second).not.toBeChecked()
    await expect(page.getByRole('alert')).toHaveText(
        'Select the records again.',
    )
    expect(example.requests.at(-1).arguments).toMatchObject({
        selection: 'snapshot-1',
    })
    await second.click()
    await expect(second).toBeChecked()
    expect(example.requests.at(-1).arguments.selection).toBeUndefined()
    await expect(page.getByRole('alert')).toBeEmpty()
})

test('caps, page-only controls and rejected mutations retain the last accepted snapshot', async (context) => {
    const example = fixture({ cap: 2, pageOnly: true })
    const page = await schemaPage(context, [example.node], example.respond)
    await expect(
        page.getByRole('checkbox', { name: 'Select current page' }),
    ).toBeDisabled()
    await expect(
        page.getByRole('button', { name: 'Select all matching' }),
    ).toHaveCount(0)
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .press('Space')
    await page.route(
        'http://filament.test/',
        (route) =>
            route.fulfill({
                status: 422,
                json: {
                    errors: {
                        'arguments.selection': [
                            'Only two records may be selected.',
                        ],
                    },
                },
            }),
        { times: 1 },
    )
    await page
        .getByRole('checkbox', { name: 'Select record oak/2', exact: true })
        .press('Space')
    await expect(page.getByRole('alert')).toHaveText(
        'Only two records may be selected.',
    )
    await expect(
        page.getByRole('checkbox', {
            name: 'Select record oak/2',
            exact: true,
        }),
    ).not.toBeChecked()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected on this page. Maximum 2.',
    )
    await page
        .getByRole('checkbox', { name: 'Select record oak/2', exact: true })
        .press('Space')
    await expect(
        page.getByRole('checkbox', {
            name: 'Select record pine:3',
            exact: true,
        }),
    ).toBeDisabled()
    await expect(page.getByRole('alert')).toBeEmpty()
})

test('bulk partial outcomes include every key, send outer table context and refresh only the table without mutation arguments', async (context) => {
    const example = fixture()
    const draft = {
        type: 'form',
        key: 'draft',
        props: { state: { name: 'Saved' }, submitActionLabel: null },
        schema: [surfaceField('draft')],
    }
    const page = await schemaPage(
        context,
        [draft, example.node],
        example.respond,
    )
    await page.getByLabel('Member name').fill('Unsaved draft')
    await page.getByRole('button', { name: 'Filters', exact: true }).click()
    await page.getByLabel('Project name').fill('Unapplied filter')
    await page.keyboard.press('Escape')
    await page
        .getByRole('button', { name: 'Select all matching', exact: true })
        .click()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.locator('.fi-ta-bulk-results li')).toHaveCount(5)
    await expect(
        page.getByText(
            "We couldn't confirm the outcome for every record. Check the results before making more changes.",
            { exact: true },
        ),
    ).toBeVisible()
    for (const status of [
        'completed',
        'rejected',
        'failed',
        'unknown',
        'unattempted',
    ])
        await expect(page.locator('.fi-ta-bulk-results')).toContainText(status)
    const outcome = page.locator('.fi-ta-bulk-results li').first()
    const recordKey = await outcome.locator('span').first().boundingBox()
    const badge = await outcome.locator('.fi-badge').boundingBox()
    expect(badge.x - recordKey.x - recordKey.width).toBeLessThan(20)
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toHaveCount(0)
    await expect(page.getByLabel('Member name')).toHaveValue('Unsaved draft')
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await page.getByRole('button', { name: 'Filters', exact: true }).click()
    await expect(page.getByLabel('Project name')).toHaveValue(
        'Unapplied filter',
    )
    const action = example.requests.find(
        (request) => request.method === 'action',
    )
    expect(action.arguments).toEqual({ reason: 'cleanup' })
    expect(action.table).toMatchObject({
        component: 'projects',
        selection: 'snapshot-1',
        filters: {},
        page: 1,
        perPage: 3,
        sort: null,
        direction: 'asc',
    })
    expect(example.requests.at(-1)).toMatchObject({
        component: 'projects',
        method: 'getRecords',
    })
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selection')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selectAll')
})

test('bulk feedback uses the action summary unless the response overrides it', async (context) => {
    const summary = 'Archived 1 of 5. Permission denied for 1.'
    for (const message of [
        undefined,
        'Review the archive results before continuing.',
    ]) {
        const example = fixture()
        const page = await schemaPage(context, [example.node], (request) => {
            const response = example.respond(request)
            if (request.method === 'action') {
                response.result.message = summary
                if (message) response.message = message
            }
            return response
        })
        await page
            .getByRole('button', { name: 'Select all matching', exact: true })
            .click()
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await page.getByRole('menuitem', { name: 'Archive selected' }).click()
        await expect(
            page.getByText(message ?? summary, { exact: true }),
        ).toBeVisible()
        await expect(page.locator('.fi-ta-bulk-results li')).toHaveCount(5)
    }
})

test('modal reads and applySurface carry table metadata separately and completion can retain selection', async (context) => {
    const modal = modalButton('projects.toolbarActions.archive', {
        label: 'Archive selected',
    })
    modal.props.bulk = true
    const example = fixture({ actions: [modal] })
    example.keep()
    const page = await schemaPage(context, [example.node], example.respond)
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .press('Space')
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Reason')
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(page.locator('.fi-ta-bulk-results')).toContainText('completed')
    for (const method of ['prepareSurface', 'applySurface']) {
        const request = example.requests.find(
            (request) => request.method === method,
        )
        expect(request.table.selection).toBe('snapshot-1')
        expect(request.arguments).not.toHaveProperty('selection')
    }
    await expect(
        page.getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        }),
    ).toBeChecked()
    await expect(dialog).toHaveCount(0)
    await expect.poll(() => example.requests.at(-1).method).toBe('getRecords')
    expect(example.requests.at(-1).arguments.selection).toBe('snapshot-1')
})

for (const modal of [false, true]) {
    test(`real bulk payload derives partial feedback ${modal ? 'in a modal' : 'directly'} inside an enclosing form and permits a new selection`, async (context) => {
        const action = modal
            ? modalButton('projects.toolbarActions.archive', {
                  label: 'Archive selected',
              })
            : button('projects.toolbarActions.archive', 'Archive selected', {
                  successRedirectUrl: '/success',
              })
        action.props.bulk = true
        action.props.successRedirectUrl = '/success'
        const example = fixture({ actions: [action] })
        example.keep()
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'editor',
                    props: {
                        state: { name: 'Saved' },
                        submitActionLabel: null,
                    },
                    schema: [surfaceField('editor'), example.node],
                },
            ],
            example.respond,
        )
        await page
            .getByLabel('Member name', { exact: true })
            .fill('Unsaved draft')
        await page
            .getByRole('checkbox', { name: 'Select current page' })
            .click()
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await page.getByRole('menuitem', { name: 'Archive selected' }).click()
        if (modal) {
            await page
                .getByRole('dialog')
                .getByLabel('Member name')
                .fill('Reason')
            await page
                .getByRole('dialog')
                .getByRole('button', { name: 'Apply', exact: true })
                .click()
        }
        await expect(page.locator('.fi-ta-bulk-results')).toContainText(
            'rejected',
        )
        await expect(
            page
                .getByText(
                    '1 of 3 records completed. Review the results by record before continuing.',
                    { exact: true },
                )
                .first(),
        ).toBeVisible()
        expect(page.url()).toBe('http://filament.test/')
        const mutation = example.requests.find(
            ({ method }) => method === (modal ? 'applySurface' : 'action'),
        )
        expect(mutation.form).toBe('editor')
        expect(mutation.table.selection).toBe('snapshot-1')
        expect(mutation.state.name).toBe('Unsaved draft')
        if (modal) {
            await page
                .getByRole('dialog')
                .getByRole('button', { name: 'Cancel', exact: true })
                .click()
            await expect(page.getByRole('dialog')).toHaveCount(0)
        }
        await page
            .getByRole('checkbox', {
                name: `Select record ${keys[0]}`,
                exact: true,
            })
            .click()
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await expect(
            page.getByRole('menuitem', { name: 'Archive selected' }),
        ).toBeEnabled()
        await page.getByRole('menuitem', { name: 'Archive selected' }).click()
        if (modal) await expect(page.getByRole('dialog')).toBeVisible()
        else
            await expect
                .poll(
                    () =>
                        example.requests.filter(
                            ({ method }) => method === 'action',
                        ).length,
                )
                .toBe(2)
    })
}

test('confirmed completion clears immediately despite a failed refresh and later reads never reuse its token', async (context) => {
    const example = fixture()
    const page = await schemaPage(context, [example.node], example.respond)
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    let completed = false
    await page.route('http://filament.test/', async (route) => {
        const request = route.request().postDataJSON()
        if (completed && request.method === 'getRecords') {
            example.requests.push(request)
            return route.fulfill({
                status: 500,
                json: { message: 'Read failed' },
            })
        }
        const response = example.respond(request)
        if (request.method === 'action') completed = true
        return route.fulfill({ json: response })
    })
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected.',
    )
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toHaveCount(0)
    await expect(
        page.getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        }),
    ).not.toBeChecked()
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect
        .poll(
            () =>
                example.requests.filter(({ method }) => method === 'getRecords')
                    .length,
        )
        .toBeGreaterThan(2)
    for (const request of example.requests
        .filter(({ method }) => method === 'getRecords')
        .slice(1))
        expect(request.arguments).not.toHaveProperty('selection')
})

test('queued bulk writes retain their own transport, table metadata and completion callback', async (context) => {
    const example = fixture()
    const liveField = surfaceField('editor')
    liveField.props.live = { debounce: 0 }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { name: 'Saved' }, submitActionLabel: null },
                schema: [liveField, example.node],
            },
        ],
        example.respond,
    )
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    let release
    const waiting = new Promise((resolve) => {
        release = resolve
    })
    let dispatched = false
    await page.route('http://filament.test/', async (route) => {
        const request = route.request().postDataJSON()
        if (request.method === 'afterStateUpdated') {
            dispatched = true
            await waiting
            return route.fulfill({
                json: { result: null, state: request.state },
            })
        }
        return route.fulfill({ json: example.respond(request) })
    })
    await page.getByLabel('Member name').fill('Draft in queue')
    await expect.poll(() => dispatched).toBe(true)
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    expect(example.requests.some(({ method }) => method === 'action')).toBe(
        false,
    )
    release()
    await expect(page.locator('.fi-ta-bulk-results')).toContainText('completed')
    const action = example.requests.find(({ method }) => method === 'action')
    expect(action.table.selection).toBe('snapshot-1')
    expect(action.form).toBe('editor')
    expect(action.arguments).toEqual({ reason: 'cleanup' })
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected.',
    )
    await expect(page.getByLabel('Member name')).toHaveValue('Draft in queue')
})

test('an inner table action does not complete the outer bulk action or discard its dirty modal', async (context) => {
    const modal = modalButton('projects.toolbarActions.archive', {
        label: 'Edit selected',
    })
    modal.props.bulk = true
    modal.surfaces.modal.unsavedChangesAlert = true
    const outer = fixture({ actions: [modal] })
    const inner = fixture()
    const page = await schemaPage(context, [outer.node], (request) => {
        if (request.method === 'prepareSurface')
            return {
                result: surfaceContent({ name: 'Outer saved' }, [
                    surfaceField(),
                    inner.node,
                ]),
            }
        if (request.method === 'readSurface' || request.method === 'surface')
            return { result: inner.respond(request.arguments.request) }
        return outer.respond(request)
    })
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Edit selected' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Dirty outer draft')
    await dialog.getByRole('checkbox', { name: 'Select current page' }).click()
    await dialog.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(dialog.locator('.fi-ta-bulk-results')).toContainText(
        'rejected',
    )
    await expect(dialog.getByLabel('Member name')).toHaveValue(
        'Dirty outer draft',
    )
    await expect(
        page.locator('.fi-ta-selection-indicator').first(),
    ).toContainText('1 record selected on this page.')
    await expect(page.locator('.fi-ta-bulk-results')).toHaveCount(1)
    expect(
        outer.requests.filter(({ method }) => method === 'getRecords'),
    ).toHaveLength(1)
})

test('a live records render waits behind deselection and refreshes using the newly accepted token', async (context) => {
    const example = fixture()
    const liveField = surfaceField('editor')
    liveField.props.live = { debounce: 0 }
    const renderMarker = {
        type: 'plain',
        key: 'render-marker',
        props: { content: 'Initial render' },
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'editor',
                props: { state: { name: 'Saved' }, submitActionLabel: null },
                schema: [liveField, example.node, renderMarker],
            },
        ],
        (request) => {
            if (request.method === 'afterStateUpdated') {
                example.requests.push(request)
                return {
                    result: null,
                    state: request.state,
                    nodes: {
                        projects: structuredClone(example.node),
                        'render-marker': {
                            ...renderMarker,
                            props: { content: 'Live render accepted' },
                        },
                    },
                }
            }
            return example.respond(request)
        },
    )
    await page.getByRole('checkbox', { name: 'Select current page' }).click()
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    const route = await pending.promise
    const mutation = route.request().postDataJSON()
    expect(mutation.arguments.deselect).toEqual([keys[0]])
    await page.getByLabel('Member name').fill('Live draft')
    await expect(
        page.getByText('Live render accepted', { exact: true }),
    ).toBeVisible()
    await expect
        .poll(() =>
            example.requests.some(
                ({ method }) => method === 'afterStateUpdated',
            ),
        )
        .toBe(true)
    await expect(page.locator('.fi-ta-content-ctn')).toHaveAttribute(
        'aria-busy',
        'true',
    )
    expect(
        example.requests.filter(({ method }) => method === 'getRecords'),
    ).toHaveLength(1)
    await route.fulfill({ json: example.respond(mutation) })
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '2 records selected on this page.',
    )
    await expect
        .poll(
            () =>
                example.requests.filter(({ method }) => method === 'getRecords')
                    .length,
        )
        .toBe(3)
    expect(example.requests.at(-1).arguments.selection).toBe('snapshot-2')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('deselect')
    await expect(
        page.getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        }),
    ).not.toBeChecked()
    await expect(page.getByLabel('Member name')).toHaveValue('Live draft')
})

for (const pageDeselect of [false, true]) {
    test(`selected but now unselectable rows can be deselected ${pageDeselect ? 'with the page' : 'individually'} but not reselected`, async (context) => {
        const example = fixture()
        const page = await schemaPage(context, [example.node], (request) => {
            const response = example.respond(request)
            if (request.method === 'getRecords')
                response.result.records[0].selectable = false
            return response
        })
        await page
            .getByRole('checkbox', { name: 'Select current page' })
            .click()
        const row = page.getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        await expect(row).toBeChecked()
        await expect(row).toBeEnabled()
        await (
            pageDeselect
                ? page.getByRole('checkbox', { name: 'Select current page' })
                : row
        ).click()
        await expect(row).not.toBeChecked()
        await expect(row).toBeDisabled()
        expect(example.requests.at(-1).arguments.deselect).toEqual(
            pageDeselect ? keys.slice(0, 3) : [keys[0]],
        )
        await page
            .getByRole('checkbox', { name: 'Select current page' })
            .click()
        await expect(row).not.toBeChecked()
        expect(example.requests.at(-1).arguments.select ?? []).not.toContain(
            keys[0],
        )
    })
}

test('a delayed bulk write keeps its accepted snapshot through a live refresh and still consumes its outcomes', async (context) => {
    const example = liveFixture()
    const page = await schemaPage(context, [example.node], example.respond)
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '1',
    )
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    const pending = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => {
        if (route.request().postDataJSON().method === 'action')
            pending.resolve(route)
        else return route.fallback()
    })
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    const route = await pending.promise
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '2',
    )
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected on this page.',
    )
    expect(
        example.requests.filter(({ method }) => method === 'getRecords'),
    ).toHaveLength(1)
    const request = route.request().postDataJSON()
    expect(request.table.selection).toBe('snapshot-1')
    await route.fulfill({ json: example.respond(request) })
    await expect(page.locator('.fi-ta-bulk-results')).toContainText('completed')
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected.',
    )
    await expect
        .poll(
            () =>
                example.requests.filter(({ method }) => method === 'getRecords')
                    .length,
        )
        .toBe(2)
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selection')
})

test('a dirty bulk dialog pauses an already running refresh, rejects stale submission and drains refresh only after dismissal', async (context) => {
    const modal = modalButton('projects.toolbarActions.archive', {
        label: 'Edit selected',
    })
    modal.props.bulk = true
    modal.surfaces.modal.unsavedChangesAlert = true
    const example = liveFixture({ actions: [modal] })
    const page = await schemaPage(context, [example.node], example.respond)
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '1',
    )
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    const pending = Promise.withResolvers()
    let reads = 0
    await page.route('http://filament.test/', (route) => {
        const request = route.request().postDataJSON()
        if (request.method === 'getRecords' && reads++ === 0)
            return pending.resolve(route)
        if (request.method === 'applySurface')
            return route.fulfill({
                status: 422,
                json: {
                    message: 'The selected snapshot expired.',
                    errors: {
                        'arguments.selection': [
                            'The selected snapshot expired.',
                        ],
                    },
                },
            })
        return route.fallback()
    })
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    const route = await pending.promise
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Edit selected' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Member name').fill('Keep this draft')
    await route.fulfill({
        json: example.respond(route.request().postDataJSON()),
    })
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.locator('.fi-ta')).toHaveAttribute(
        'data-refresh-version',
        '3',
    )
    await expect(dialog.getByLabel('Member name')).toHaveValue(
        'Keep this draft',
    )
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected on this page.',
    )
    expect(reads).toBe(1)
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click()
    await expect(
        page
            .getByText('The selected snapshot expired.', { exact: true })
            .first(),
    ).toBeVisible()
    await expect(dialog.getByLabel('Member name')).toHaveValue(
        'Keep this draft',
    )
    expect(reads).toBe(1)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Discard changes', exact: true })
        .click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect.poll(() => reads).toBe(2)
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected.',
    )
})

test('selection changes never reset a blocked ordinary toolbar action inside a mixed group', async (context) => {
    const ordinary = button('projects.toolbarActions.export', 'Export report', {
        bulk: undefined,
    })
    const example = fixture({ actions: [archive, ordinary] })
    const page = await schemaPage(context, [example.node], (request) => {
        if (request.component === ordinary.key) {
            example.requests.push(request)
            return {
                result: null,
                outcome: 'partialSuccess',
                message: 'Check the export before continuing.',
            }
        }
        return example.respond(request)
    })
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Export report' }).click()
    await expect(
        page.getByText('Check the export before continuing.', { exact: true }),
    ).toBeVisible()
    for (const key of [keys[0], keys[1]]) {
        await page
            .getByRole('checkbox', {
                name: `Select record ${key}`,
                exact: true,
            })
            .click()
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await expect(
            page.getByRole('menuitem', { name: 'Export report' }),
        ).toBeDisabled()
        await expect(
            page.getByRole('menuitem', { name: 'Archive selected' }),
        ).toBeEnabled()
        await page.keyboard.press('Escape')
    }
    await page.getByRole('button', { name: 'Clear selection' }).click()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await expect(
        page.getByRole('menuitem', { name: 'Export report' }),
    ).toBeDisabled()
    const calls = example.requests.filter(
        ({ component }) => component === ordinary.key,
    )
    expect(calls).toHaveLength(1)
    expect(calls[0].table).toMatchObject({ component: 'projects', filters: {} })
    expect(calls[0].table).not.toHaveProperty('selection')
    expect(calls[0].table).not.toHaveProperty('key')
})

for (const modal of [false, true]) {
    test(`HTTP 409 refreshes an expired bulk selection ${modal ? 'after dismissing its dirty dialog' : 'directly'} without a queued live refresh`, async (context) => {
        const action = modal
            ? modalButton('projects.toolbarActions.archive', {
                  label: 'Archive selected',
              })
            : archive
        if (modal) {
            action.props.bulk = true
            action.surfaces.modal.unsavedChangesAlert = true
        }
        const example = fixture({ actions: [action], pageOnly: true })
        const page = await schemaPage(context, [example.node], example.respond)
        await page
            .getByRole('checkbox', {
                name: `Select record ${keys[0]}`,
                exact: true,
            })
            .click()
        let attempts = 0
        await page.route('http://filament.test/', (route) => {
            const request = route.request().postDataJSON()
            if (request.method !== (modal ? 'applySurface' : 'action'))
                return route.fallback()
            attempts++
            example.requests.push(request)
            example.expire()
            return route.fulfill({ status: 409, json: { message: 'Conflict' } })
        })
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await page.getByRole('menuitem', { name: 'Archive selected' }).click()
        const dialog = page.getByRole('dialog')
        if (modal) {
            await dialog.getByLabel('Member name').fill('Keep this draft')
            await dialog
                .getByRole('button', { name: 'Apply', exact: true })
                .click()
        }
        const message = `The selected records or action state changed. ${modal ? 'Close this dialog and review the refreshed selection before continuing.' : 'Review the refreshed selection before continuing.'}`
        await expect(
            page.getByText(message, { exact: true }).first(),
        ).toBeVisible()
        const reads = () =>
            example.requests.filter(({ method }) => method === 'getRecords')
        if (modal) {
            await expect(
                dialog.getByText(message, { exact: true }),
            ).toBeVisible()
            await expect(dialog.getByLabel('Member name')).toHaveValue(
                'Keep this draft',
            )
            expect(reads()).toHaveLength(1)
            await expect(
                page.locator('.fi-ta-selection-indicator'),
            ).toContainText('1 record selected on this page.')
            await dialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click()
            await page
                .getByRole('alertdialog')
                .getByRole('button', { name: 'Discard changes', exact: true })
                .click()
            await expect(dialog).toHaveCount(0)
        }
        await expect.poll(() => reads().length).toBe(2)
        expect(reads().at(-1).arguments.selection).toBe('snapshot-1')
        expect(reads().at(-1).arguments).not.toHaveProperty('select')
        await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
            'No records selected.',
        )
        expect(attempts).toBe(1)
        await page
            .getByRole('checkbox', {
                name: `Select record ${keys[1]}`,
                exact: true,
            })
            .click()
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await expect(
            page.getByRole('menuitem', { name: 'Archive selected' }),
        ).toBeEnabled()
    })
}

for (const status of [409, 422]) {
    for (const modal of [false, true]) {
        test(`an HTTP ${status} ${modal ? 'modal' : 'direct'} bulk refusal preserves pending non-live parent hooks for a successful write`, async (context) => {
            const action = modal
                ? modalButton('projects.toolbarActions.archive', {
                      label: 'Archive selected',
                  })
                : archive
            action.props.bulk = true
            const example = fixture({ actions: [action] })
            const save = button('editor.save', 'Save parent', {
                bulk: undefined,
            })
            const hooks = []
            const page = await schemaPage(
                context,
                [
                    {
                        type: 'form',
                        key: 'editor',
                        props: {
                            state: { name: 'Saved' },
                            submitActionLabel: null,
                        },
                        schema: [surfaceField('editor'), example.node, save],
                    },
                ],
                (request) => {
                    if (request.component !== save.key)
                        return example.respond(request)
                    example.requests.push(request)
                    if (request.updated?.includes('name'))
                        hooks.push({
                            old: request.old.name,
                            value: request.state.name,
                        })
                    return {
                        result: null,
                        state: {
                            ...request.state,
                            name: hooks.length
                                ? 'Hook applied: Unsaved draft'
                                : request.state.name,
                        },
                    }
                },
            )
            await page
                .getByRole('checkbox', { name: 'Select current page' })
                .click()
            const parent = page.getByLabel('Member name', { exact: true })
            await parent.fill('Unsaved draft')
            const refreshing = Promise.withResolvers()
            const limitMessage = 'You may select at most 2 records.'
            await page.route('http://filament.test/', (route) => {
                const request = route.request().postDataJSON()
                if (request.method === 'getRecords')
                    return refreshing.resolve(route)
                if (
                    request.component !== action.key ||
                    request.method !== (modal ? 'applySurface' : 'action')
                )
                    return route.fallback()
                example.requests.push(request)
                if (status === 409) example.expire()
                return route.fulfill({
                    status,
                    json:
                        status === 409
                            ? { message: 'Conflict' }
                            : {
                                  message: limitMessage,
                                  errors: {
                                      'arguments.selection': [limitMessage],
                                  },
                              },
                })
            })
            await page.getByRole('button', { name: 'Bulk actions' }).click()
            await page
                .getByRole('menuitem', { name: 'Archive selected' })
                .click()
            if (modal) {
                const dialog = page.getByRole('dialog')
                await dialog
                    .getByRole('button', { name: 'Apply', exact: true })
                    .click()
            }
            await expect(
                page
                    .getByText(
                        status === 409
                            ? /The selected records or action state changed/
                            : limitMessage,
                    )
                    .first(),
            ).toBeVisible()
            if (modal) {
                const dialog = page.getByRole('dialog')
                await dialog
                    .getByRole('button', { name: 'Cancel', exact: true })
                    .click()
                await expect(dialog).toHaveCount(0)
            }
            const refresh = await refreshing.promise
            await refresh.fulfill({
                json: example.respond(refresh.request().postDataJSON()),
            })
            await expect(
                page.locator('.fi-ta-selection-indicator'),
            ).toContainText(
                status === 409 ? 'No records selected.' : '3 records selected',
            )
            await expect(parent).toHaveValue('Unsaved draft')
            const refused = example.requests.find(
                ({ method }) => method === (modal ? 'applySurface' : 'action'),
            )
            expect(refused.updated).toEqual(['name'])
            expect(refused.old).toEqual({ name: 'Saved' })
            await page
                .getByRole('button', { name: 'Save parent', exact: true })
                .click()
            await expect
                .poll(() => example.requests.at(-1).component)
                .toBe(save.key)
            expect(example.requests.at(-1).updated).toEqual(['name'])
            expect(example.requests.at(-1).old).toEqual({ name: 'Saved' })
            expect(hooks).toEqual([{ old: 'Saved', value: 'Unsaved draft' }])
            await expect(parent).toHaveValue('Hook applied: Unsaved draft')
        })
    }
}

for (const kind of ['ordinary', 'operation refusal', 'surface read']) {
    test(`HTTP 409 for an unrelated ${kind} does not refresh the bulk selection`, async (context) => {
        const action =
            kind === 'surface read'
                ? modalButton('projects.toolbarActions.archive', {
                      label: 'Archive selected',
                  })
                : button('projects.toolbarActions.export', 'Export report')
        action.props.bulk = kind !== 'ordinary'
        const example = fixture({
            actions: kind === 'ordinary' ? [archive, action] : [action],
        })
        const page = await schemaPage(context, [example.node], example.respond)
        await page
            .getByRole('checkbox', { name: 'Select current page' })
            .click()
        let attempts = 0
        await page.route('http://filament.test/', (route) => {
            const request = route.request().postDataJSON()
            if (request.component !== action.key) return route.fallback()
            attempts++
            return route.fulfill({
                status: 409,
                ...(kind === 'operation refusal' && {
                    headers: { 'X-Filament-Edit-Refusal': 'operation' },
                }),
                json: { message: 'Conflict' },
            })
        })
        await page.getByRole('button', { name: 'Bulk actions' }).click()
        await page.getByRole('menuitem', { name: action.props.label }).click()
        await expect.poll(() => attempts).toBe(1)
        if (kind === 'surface read')
            await expect(
                page.getByRole('dialog').getByRole('alert'),
            ).toBeVisible()
        else
            await expect(
                page
                    .getByText(
                        "Your changes couldn't be applied. Check them and try again.",
                        { exact: true },
                    )
                    .first(),
            ).toBeVisible()
        await expect(
            page.getByText(/The selected records or action state changed/),
        ).toHaveCount(0)
        expect(
            example.requests.filter(({ method }) => method === 'getRecords'),
        ).toHaveLength(1)
        await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
            '3 records selected',
        )
    })
}

test('server expiry clears selection without replaying select-all on a subsequent sort', async (context) => {
    const example = fixture()
    const page = await schemaPage(context, [example.node], example.respond)
    await page
        .getByRole('button', { name: 'Select all matching', exact: true })
        .click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '5 records selected',
    )
    example.expire()
    await page.getByRole('button', { name: 'Name', exact: true }).click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        'No records selected',
    )
    await expect(page.locator('.fi-sr-only[role="status"]')).toHaveText(
        'Selection cleared.',
    )
    expect(example.requests.at(-1).arguments.selection).toBe('snapshot-1')
    expect(example.requests.at(-1).arguments).not.toHaveProperty('selectAll')
})

test('a maximum of one lets the server replace the selected row and checkboxes stay above clickable row overlays', async (context) => {
    const example = fixture({ cap: 1 })
    const page = await schemaPage(context, [example.node], example.respond)
    const first = page.getByRole('checkbox', {
        name: `Select record ${keys[0]}`,
        exact: true,
    })
    const second = page.getByRole('checkbox', {
        name: 'Select record oak/2',
        exact: true,
    })
    await first.click()
    await expect(first).toBeChecked()
    await expect(second).toBeEnabled()
    await second.click()
    await expect(second).toBeChecked()
    await expect(first).not.toBeChecked()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected',
    )
    expect(example.requests.at(-1).arguments).toMatchObject({
        selection: 'snapshot-1',
        select: ['oak/2'],
    })
    expect(
        example.requests.every((request) => request.method === 'getRecords'),
    ).toBe(true)
    const layers = await page.getByRole('checkbox').evaluateAll((checkboxes) =>
        checkboxes.map((checkbox) => ({
            position: getComputedStyle(checkbox).position,
            layer: getComputedStyle(checkbox).zIndex,
        })),
    )
    expect(
        layers.every(
            ({ position, layer }) => position === 'relative' && layer === '1',
        ),
    ).toBe(true)
})

test('shift selection spans only selectable current-page rows and pending mutations do not become the action snapshot', async (context) => {
    const example = fixture()
    const live = { filtersLayout: 'above_content', deferredFilters: false }
    Object.assign(example.node.props, live)
    const page = await schemaPage(context, [example.node], (request) => {
        const response = example.respond(request)
        if (request.method === 'getRecords')
            Object.assign(response.result, live)
        return response
    })
    const filter = page.getByRole('textbox', { name: 'Project name' })
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .click()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected',
    )
    const pending = Promise.withResolvers()
    await page.route(
        'http://filament.test/',
        (route) => pending.resolve(route),
        { times: 1 },
    )
    await page
        .getByRole('checkbox', { name: 'Select record pine:3', exact: true })
        .click({ modifiers: ['Shift'] })
    const route = await pending.promise
    expect(route.request().postDataJSON().arguments).toMatchObject({
        selection: 'snapshot-1',
        select: keys.slice(0, 3),
    })
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '1 record selected',
    )
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toBeDisabled()
    await expect(filter).toBeDisabled()
    await route.fallback()
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '3 records selected',
    )
    await expect(filter).toBeEditable()
    await page.getByRole('button', { name: 'Bulk actions' }).click()
    await page.getByRole('menuitem', { name: 'Archive selected' }).click()
    await expect(page.locator('.fi-ta-bulk-results li')).toHaveCount(3)
    expect(
        example.requests.find((request) => request.method === 'action').table
            .selection,
    ).toBe('snapshot-2')
})

test('all matching uses eligible records rather than raw totals and selection stays accessible in dark, light and narrow RTL', async (context) => {
    const example = fixture({ cap: 5 })
    const page = await schemaPage(context, [example.node], example.respond)
    await expect(
        page.getByRole('button', { name: 'Select all matching' }),
    ).toBeEnabled()
    await page
        .getByRole('button', { name: 'Select all matching' })
        .press('Enter')
    await expect(page.locator('.fi-ta-selection-indicator')).toContainText(
        '5 records selected across all matching results',
    )
    await page
        .getByRole('checkbox', {
            name: `Select record ${keys[0]}`,
            exact: true,
        })
        .press('Space')
    await expect(
        page.getByRole('checkbox', { name: 'Select current page' }),
    ).toHaveAttribute('aria-checked', 'mixed')
    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    await page.setViewportSize({ width: 390, height: 844 })
    await checkAccessibility(page)
    await page.getByRole('button', { name: 'Bulk actions' }).press('Enter')
    await expect(
        page.getByRole('menuitem', { name: 'Archive selected' }),
    ).toBeVisible()
    const selectionText = await page
        .locator('.fi-ta-selection-indicator > span')
        .boundingBox()
    const menu = await page
        .getByRole('menuitem', { name: 'Archive selected' })
        .boundingBox()
    expect(menu.y).toBeGreaterThanOrEqual(
        selectionText.y + selectionText.height,
    )
    await checkAccessibility(page)
    await page.keyboard.press('Escape')
    await expect(
        page.getByRole('button', { name: 'Bulk actions' }),
    ).toBeFocused()
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true)
})
