import type {
    ModalTableSelectFieldProps,
    TableProps,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    component,
    emptyState,
    form,
    options,
    SchemaStory,
    select,
    slot,
} from './support/schema'
import type { Server } from './support/server'

const people = [
    ['Leila Mansour', 'Design'],
    ['James Chen', 'Engineering'],
    ['Aisha Khan', 'Support'],
    ['Sofia Ortega', 'Engineering'],
    ['Kai Nakamura', 'Design'],
    ['Samuel Jones', 'Support'],
    ['Clara Fischer', 'Design'],
    ['Zain Ali', 'Engineering'],
].map(([name, team], index) => ({
    key: String(index + 1),
    name,
    team,
    email: `${name.toLowerCase().replace(' ', '.')}@example.com`,
}))

const labels = Object.fromEntries(people.map(({ key, name }) => [key, name]))

const server: Server = ({
    method,
    component: key,
    state,
    arguments: input,
}) => {
    if (method !== 'getRecords') return { result: null }

    const multiple = key === 'form.members'
    const value = state[multiple ? 'members' : 'owner']
    const chosen = new Set<string>(
        input.initialize
            ? [value]
                  .flat()
                  .filter((item): item is string => typeof item === 'string')
            : typeof input.selection === 'string'
              ? input.selection.split(',')
              : [],
    )
    if (Array.isArray(input.select)) {
        if (!multiple) chosen.clear()
        for (const key of input.select) chosen.add(key)
    }
    if (Array.isArray(input.deselect)) {
        for (const key of input.deselect) chosen.delete(key)
    }
    const selectedOptions = [...chosen].map((value) => ({
        value,
        label: labels[value],
    }))
    if (input.confirm) return { result: { selectedOptions } }

    const search = typeof input.search === 'string' ? input.search : ''
    const filters = input.filters as { team?: string } | undefined
    const matches = people.filter(
        ({ name, team, email }) =>
            (!filters?.team || filters.team === team) &&
            `${name} ${email}`.toLowerCase().includes(search.toLowerCase()),
    )
    const sort = input.sort === 'name' ? 'name' : null
    const direction = input.direction === 'desc' ? 'desc' : 'asc'
    if (sort)
        matches.sort(
            (left, right) =>
                left.name.localeCompare(right.name) *
                (direction === 'asc' ? 1 : -1),
        )
    const page = Number(input.page ?? 1)
    const perPage = Number(input.perPage ?? 5)
    return {
        result: {
            columns: [
                { name: 'name', label: 'Name', sortable: true },
                { name: 'email', label: 'Email', sortable: false },
                { name: 'team', label: 'Team', sortable: false },
            ],
            records: matches
                .slice((page - 1) * perPage, page * perPage)
                .map(({ key, name, email, team }) => ({
                    key,
                    cells: [name, email, team].map((state) =>
                        component('text-column', { state }),
                    ),
                    selectable: true,
                    ...(chosen.has(key) && { selected: true }),
                })),
            searchable: true,
            searchPlaceholder: 'Search names or emails',
            search,
            filters: [
                select('team', 'Team', {
                    placeholder: 'All teams',
                    options: options({
                        Design: 'Design',
                        Engineering: 'Engineering',
                        Support: 'Support',
                    }),
                }),
            ],
            appliedFilters: filters,
            sort,
            direction,
            page,
            perPage,
            total: matches.length,
            paginationPageOptions: [5, 10],
            hasRecordUrl: false,
            maxSelectableRecords: multiple ? 5 : 1,
            selectedOptions,
            ...(chosen.size && {
                recordSelection: {
                    token: [...chosen].join(','),
                    count: chosen.size,
                    all: false,
                    excluded: 0,
                },
            }),
            emptyState: [
                slot('emptyState', [
                    emptyState('No matching people', {
                        description: 'Try a different name or team.',
                    }),
                ]),
            ],
        } satisfies TableProps,
    }
}

function directory(
    name: string,
    label: string,
    values: string[],
    props: Partial<ModalTableSelectFieldProps> = {},
) {
    const multiple = name !== 'owner'
    return component(
        'modalTableSelect',
        {
            name,
            label,
            multiple,
            badge: multiple,
            badgeColor: null,
            optionLabels: Object.fromEntries(
                values.map((key) => [key, labels[key]]),
            ),
            helperText: null,
            required: false,
            disabled: false,
            placeholder: 'Nobody selected',
            live: null,
            ...(!props.disabled && {
                selectAction: {
                    label: multiple ? 'Choose members' : 'Choose owner',
                    icon: 'forms::components.modal-table-select.actions.select',
                },
                modal: {
                    heading: multiple ? 'Choose members' : 'Choose owner',
                    description: null,
                    width: '4xl',
                    autofocus: true,
                    slideOver: multiple,
                    closeButton: true,
                    submitActionLabel: 'Confirm selection',
                    cancelActionLabel: 'Cancel',
                },
            }),
            ...props,
        },
        { key: `form.${name}` },
    )
}

const meta = {
    title: 'Fields/Modal table select',
    parameters: { server },
} satisfies Meta
export default meta
type Story = StoryObj<typeof meta>

export const Single: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [directory('owner', 'Project owner', [])],
                    { owner: null },
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}

export const Multiple: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        directory('members', 'Project members', ['2', '7'], {
                            helperText: 'Choose up to five people.',
                        }),
                    ],
                    { members: ['2', '7'] },
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        directory('owner', 'Project owner', ['1'], {
                            badge: true,
                            badgeColor: 'success',
                        }),
                        directory('members', 'Project members', ['4', '2'], {
                            badge: false,
                        }),
                        directory('reviewers', 'Reviewers', ['5', '8'], {
                            disabled: true,
                        }),
                    ],
                    { owner: '1', members: ['4', '2'], reviewers: ['5', '8'] },
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}
