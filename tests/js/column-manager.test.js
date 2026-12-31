import { test } from 'node:test'
import assert from 'node:assert/strict'
import filamentTableColumnManager from '../../packages/tables/resources/js/components/column-manager.js'

const createColumn = (name, overrides = {}) => ({
    type: 'column',
    name,
    label: name,
    isHidden: false,
    isToggled: true,
    isToggleable: true,
    isToggledHiddenByDefault: false,
    ...overrides,
})

const createGroup = (name, columns, overrides = {}) => ({
    type: 'group',
    name,
    label: name,
    isHidden: false,
    isToggled: true,
    isToggleable: true,
    isToggledHiddenByDefault: null,
    columns,
    ...overrides,
})

const createComponent = (columns, { isLive = false } = {}) => {
    const calls = []
    const component = filamentTableColumnManager({ columns, isLive })

    component.deferredColumns = JSON.parse(JSON.stringify(columns))
    component.$nextTick = (callback) => callback()
    component.$wire = {
        call: async (...parameters) => {
            calls.push(parameters)
        },
    }

    return { component, calls }
}

const createMoveButton = () => ({
    disabled: false,
    parentElement: {
        getClientRects: () => [{}],
        querySelector: () => null,
    },
    focus: () => {},
})

test('reordering top-level columns preserves hidden columns, hidden groups, and unlabeled items at their positions', () => {
    const { component } = createComponent([
        createColumn('leading_hidden', { isHidden: true, isToggled: false }),
        createColumn('first'),
        createColumn('middle_hidden', { isHidden: true, isToggled: false }),
        createGroup(
            'hidden_group',
            [
                createColumn('group_first', { isToggled: false }),
                createColumn('group_second'),
            ],
            { isHidden: true },
        ),
        createColumn('unlabeled', { label: '' }),
        createColumn('last'),
        createColumn('trailing_hidden', { isHidden: true, isToggled: false }),
    ])

    component.reorderColumns(['column::last', 'column::first'])

    assert.equal(component.hasReordered, true)
    assert.deepEqual(
        component.deferredColumns.map((item) => [
            item.type,
            item.name,
            item.isToggled,
        ]),
        [
            ['column', 'leading_hidden', false],
            ['column', 'last', true],
            ['column', 'middle_hidden', false],
            ['group', 'hidden_group', true],
            ['column', 'unlabeled', true],
            ['column', 'first', true],
            ['column', 'trailing_hidden', false],
        ],
    )
    assert.deepEqual(
        component.deferredColumns[3].columns.map((column) => [
            column.name,
            column.isToggled,
        ]),
        [
            ['group_first', false],
            ['group_second', true],
        ],
    )
})

test('reordering columns inside a group preserves hidden and unlabeled columns at their positions', () => {
    const { component } = createComponent([
        createGroup('details', [
            createColumn('hidden_before', { isHidden: true, isToggled: false }),
            createColumn('alpha'),
            createColumn('hidden_between', {
                isHidden: true,
                isToggled: false,
            }),
            createColumn('unlabeled', { label: '' }),
            createColumn('beta'),
            createColumn('hidden_after', { isHidden: true, isToggled: false }),
        ]),
    ])

    component.reorderGroupColumns(['column::beta', 'column::alpha'], 'details')

    assert.equal(component.hasReordered, true)
    assert.deepEqual(
        component.deferredColumns[0].columns.map((column) => [
            column.name,
            column.isToggled,
        ]),
        [
            ['hidden_before', false],
            ['beta', true],
            ['hidden_between', false],
            ['unlabeled', true],
            ['alpha', true],
            ['hidden_after', false],
        ],
    )
})

test('reordering preserves columns and groups whose names contain `::`', () => {
    const { component } = createComponent([
        createColumn('meta::title'),
        createGroup('User::Details', [
            createColumn('profile::first_name'),
            createColumn('profile::last_name'),
        ]),
        createColumn('status'),
    ])

    component.reorderColumns([
        'group::User::Details',
        'column::status',
        'column::meta::title',
    ])

    assert.deepEqual(
        component.deferredColumns.map((item) => [item.type, item.name]),
        [
            ['group', 'User::Details'],
            ['column', 'status'],
            ['column', 'meta::title'],
        ],
    )

    component.reorderGroupColumns(
        ['column::profile::last_name', 'column::profile::first_name'],
        'User::Details',
    )

    assert.deepEqual(
        component.deferredColumns[0].columns.map((column) => column.name),
        ['profile::last_name', 'profile::first_name'],
    )
})

test('moving visible columns keeps hidden columns in place and sends the full state in live mode', async () => {
    const previousDocument = globalThis.document
    globalThis.document = {
        activeElement: null,
        createElement: () => {
            let text = ''

            return {
                set innerHTML(value) {
                    text = value
                },
                get textContent() {
                    return text
                },
            }
        },
    }

    try {
        const { component, calls } = createComponent(
            [
                createColumn('first'),
                createColumn('secret', { isHidden: true, isToggled: false }),
                createColumn('last'),
                createGroup('details', [
                    createColumn('nested_hidden', {
                        isHidden: true,
                        isToggled: false,
                    }),
                    createColumn('nested_first'),
                    createColumn('nested_last'),
                ]),
            ],
            { isLive: true },
        )

        const topButton = createMoveButton()
        await component.moveColumn(
            component.deferredColumns[2],
            'up',
            null,
            topButton,
            'Moved :column to :position of :count',
        )

        assert.equal(component.reorderAnnouncement, 'Moved last to 1 of 3')
        assert.deepEqual(
            component.deferredColumns.map((item) => item.name),
            ['last', 'secret', 'first', 'details'],
        )
        assert.equal(calls.length, 1)
        assert.equal(calls[0][0], 'applyTableColumnManager')
        assert.deepEqual(
            calls[0][1].map((item) => [item.name, item.isToggled]),
            [
                ['last', true],
                ['secret', false],
                ['first', true],
                ['details', true],
            ],
        )
        assert.equal(calls[0][2], true)

        const groupButton = createMoveButton()
        await component.moveColumn(
            component.deferredColumns[3].columns[2],
            'up',
            'details',
            groupButton,
            'Moved :column to :position of :count in :group',
        )

        assert.equal(
            component.reorderAnnouncement,
            'Moved nested_last to 1 of 2 in details',
        )
        assert.deepEqual(
            component.deferredColumns[3].columns.map((column) => [
                column.name,
                column.isToggled,
            ]),
            [
                ['nested_hidden', false],
                ['nested_last', true],
                ['nested_first', true],
            ],
        )
        assert.equal(calls.length, 2)
        assert.deepEqual(
            calls[1][1][3].columns.map((column) => [
                column.name,
                column.isToggled,
            ]),
            [
                ['nested_hidden', false],
                ['nested_last', true],
                ['nested_first', true],
            ],
        )
    } finally {
        globalThis.document = previousDocument
    }
})

test('reordering distinguishes a group and column with the same name and ignores duplicate or malformed IDs', () => {
    const { component } = createComponent([
        createColumn('status'),
        createGroup('status', [createColumn('status_label')]),
        createColumn('title'),
    ])

    component.reorderColumns([
        'malformed',
        'group::status',
        'group::status',
        'column::title',
        'column::status',
    ])

    assert.deepEqual(
        component.deferredColumns.map((item) => [item.type, item.name]),
        [
            ['group', 'status'],
            ['column', 'title'],
            ['column', 'status'],
        ],
    )
})
