import type { SelectFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    button,
    component,
    form,
    options,
    SchemaStory,
    select,
    selectProps,
    slot,
} from './support/schema'
import { rejectWith, type Server } from './support/server'

const countries = options({
    gb: 'United Kingdom',
    ie: 'Ireland',
    fr: 'France',
    de: 'Germany',
    nl: 'Netherlands',
    es: 'Spain',
    pt: 'Portugal',
    it: 'Italy',
    us: 'United States',
    ca: 'Canada',
    au: 'Australia',
    nz: 'New Zealand',
})

const timezones = [
    {
        label: 'Europe',
        options: options({
            'Europe/London': 'London (GMT+0)',
            'Europe/Paris': 'Paris (GMT+1)',
            'Europe/Berlin': 'Berlin (GMT+1)',
        }),
    },
    {
        label: 'Americas',
        options: options({
            'America/New_York': 'New York (GMT−5)',
            'America/Chicago': 'Chicago (GMT−6)',
            'America/Los_Angeles': 'Los Angeles (GMT−8)',
        }),
    },
]

const meta = {
    title: 'Fields/Select',
    args: selectProps('country', 'Country', {
        options: countries,
        placeholder: 'Select a country',
        helperText: 'Used for tax calculations.',
    }),
    argTypes: {
        ...textControls(
            'placeholder',
            'helperText',
            'prefix',
            'suffix',
            'prefixIcon',
            'suffixIcon',
            'hint',
            'hintIcon',
            'loadingPlaceholder',
            'maxItemsMessage',
            'noOptionsMessage',
            'noSearchResultsMessage',
            'searchPrompt',
            'searchingMessage',
        ),
        prefixIconColor: { control: 'select', options: colors },
        suffixIconColor: { control: 'select', options: colors },
    },
    render: (props) => (
        <SchemaStory
            schema={[form([component('select', props)], { country: null })]}
        />
    ),
} satisfies Meta<SelectFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** The enhanced select. Turn on `searchable`, `multiple` or `native` in Controls. */
export const Playground: Story = {
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(
            await canvas.findByRole('combobox', { name: 'Country' }),
        )
    },
}

export const Variations: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        select('status', 'Status (native)', {
                            native: true,
                            options: options({
                                draft: 'Draft',
                                review: 'In review',
                                published: 'Published',
                            }),
                        }),
                        select('country', 'Country (searchable)', {
                            searchable: true,
                            options: countries,
                            placeholder: 'Search countries',
                        }),
                        select('regions', 'Regions (multiple)', {
                            multiple: true,
                            searchable: true,
                            options: countries,
                        }),
                        select('timezone', 'Time zone (grouped)', {
                            options: timezones,
                        }),
                        select('plan', 'Plan (with disabled option)', {
                            options: [
                                { value: 'starter', label: 'Starter' },
                                { value: 'team', label: 'Team' },
                                {
                                    value: 'enterprise',
                                    label: 'Enterprise (contact sales)',
                                    disabled: true,
                                },
                            ],
                        }),
                    ],
                    {
                        status: 'review',
                        country: 'gb',
                        regions: ['fr', 'de', 'nl'],
                        timezone: 'Europe/London',
                        plan: 'team',
                    },
                ),
            ]}
        />
    ),
}

const pageSize = 20
let failNextPage = false

const projects = ['Atlas', 'Harbor'].flatMap((client) =>
    Array.from({ length: 60 }, (_, index) => ({
        value: `${client}-${index + 1}`,
        label: `${client} · Project ${String(index + 1).padStart(2, '0')}`,
    })),
)

const projectLabels = (state: Record<string, unknown>) =>
    Object.fromEntries(
        projects
            .filter(({ value }) => Object.values(state).includes(value))
            .map(({ value, label }) => [value, label]),
    )

const projectFields = (state: Record<string, unknown> = {}) => {
    const optionLabels = projectLabels(state)

    return [
        select('project', 'Project', {
            searchable: true,
            searchesServer: true,
            searchesPages: true,
            optionsLimit: pageSize,
            optionLabels,
            searchDebounce: 250,
            placeholder: 'Find a project',
            searchPrompt: 'Search by client or project name',
            helperText:
                'Search “Atlas” and scroll, or try “Harbor” to retry a failed page.',
            noSearchResultsMessage: 'No matching projects.',
        }),
        select('related', 'Related project', {
            searchesServer: true,
            searchesPages: true,
            optionsLimit: pageSize,
            optionLabels,
            placeholder: 'Browse projects',
        }),
    ]
}

const projectServer: Server = (request) => {
    if (request.method === 'submit') {
        return {
            result: null,
            submitted: {
                state: request.state,
                schema: projectFields(request.state),
            },
        }
    }
    if (request.method !== 'optionsPage') return { result: null }

    const { search, page } = request.arguments
    const query = typeof search === 'string' ? search.trim().toLowerCase() : ''
    if (page === 1) failNextPage = query === 'harbor'
    if (page === 2 && failNextPage && query === 'harbor') {
        failNextPage = false
        throw new Error('Could not load more projects.')
    }

    const matches = projects.filter(({ label }) =>
        label.toLowerCase().includes(query),
    )
    const start = (Number(page) - 1) * pageSize

    return {
        result: {
            options: matches.slice(start, start + pageSize),
            hasMore: start + pageSize < matches.length,
        },
    }
}

/** Search for “Atlas” to browse three pages or “Harbor” to retry the second page. */
export const PaginatedSearch: Story = {
    parameters: { server: projectServer },
    render: () => (
        <SchemaStory
            schema={[form(projectFields(), { project: null, related: null })]}
        />
    ),
}

export const Affixes: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        select('currency', 'Currency', {
                            prefixIcon: 'heroicon-banknotes',
                            options: options({
                                usd: 'US dollar',
                                eur: 'Euro',
                                gbp: 'Pound sterling',
                            }),
                        }),
                        select('domain', 'Domain', {
                            prefix: 'https://',
                            suffix: '.com',
                            options: options({
                                acme: 'acme',
                                globex: 'globex',
                                initech: 'initech',
                            }),
                        }),
                    ],
                    { currency: 'gbp', domain: 'acme' },
                ),
            ]}
        />
    ),
}

/** Buttons beside the select, such as creating or editing the chosen option. */
export const WithAttachedActions: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        select(
                            'category',
                            'Category',
                            {
                                searchable: true,
                                options: options({
                                    design: 'Design',
                                    engineering: 'Engineering',
                                    marketing: 'Marketing',
                                }),
                            },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        button('Edit category', {
                                            trigger: 'iconButton',
                                            icon: 'heroicon-pencil-square',
                                            color: 'gray',
                                        }),
                                        button('Create category', {
                                            trigger: 'iconButton',
                                            icon: 'heroicon-plus',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        select(
                            'owner',
                            'Owner',
                            {
                                options: options({
                                    ada: 'Ada Lovelace',
                                    grace: 'Grace Hopper',
                                    linus: 'Linus Torvalds',
                                }),
                            },
                            {
                                schema: [
                                    slot('hintActions', [
                                        button('Assign to me', {
                                            trigger: 'link',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                    ],
                    { category: 'design', owner: null },
                ),
            ]}
        />
    ),
}

export const Limits: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        select('tags', 'Tags', {
                            multiple: true,
                            maxItems: 3,
                            maxItemsMessage:
                                'You can choose up to :count tags.',
                            options: options({
                                bug: 'Bug',
                                feature: 'Feature',
                                docs: 'Documentation',
                                ux: 'User experience',
                                perf: 'Performance',
                            }),
                        }),
                        select('empty', 'Assignee', {
                            options: [],
                            noOptionsMessage:
                                'Invite a teammate to assign work.',
                        }),
                    ],
                    { tags: ['bug', 'docs', 'perf'], empty: null },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    parameters: {
        server: rejectWith({
            country: 'Choose where your business is registered.',
        }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        select('country', 'Country', {
                            required: true,
                            options: countries,
                            placeholder: 'Select a country',
                        }),
                        select('locked', 'Billing country', {
                            disabled: true,
                            options: countries,
                        }),
                    ],
                    { country: null, locked: 'gb' },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}
