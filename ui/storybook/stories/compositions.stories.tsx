import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    actionGroup,
    button,
    checkbox,
    component,
    confirmedButton,
    entryItem,
    fileUploadProps,
    form,
    options,
    radio,
    repeater,
    SchemaStory,
    section,
    select,
    slot,
    textEntry,
    textInput,
} from './support/schema'
import { rejectWith } from './support/server'

const meta = {
    title: 'Compositions/Pages',
    render: () => <div />,
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

const iconButton = (label: string, icon: string, color = 'gray') =>
    button(label, { trigger: 'iconButton', icon, color, tooltip: label })

/** Every field type with buttons attached, beside the label, before or after the input. */
export const FieldsWithActions: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        textInput(
                            'search',
                            'Search',
                            {
                                prefixIcon: 'heroicon-magnifying-glass',
                                inlinePrefix: true,
                            },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        button('Search', { color: 'primary' }),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'url',
                            'Webhook URL',
                            { type: 'url', prefix: 'https://' },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        iconButton(
                                            'Send test event',
                                            'heroicon-paper-airplane',
                                        ),
                                        iconButton(
                                            'Open in a new tab',
                                            'heroicon-arrow-top-right-on-square',
                                        ),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'secret',
                            'Signing secret',
                            {
                                type: 'password',
                                revealable: true,
                                readOnly: true,
                                copyable: true,
                            },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        iconButton(
                                            'Rotate secret',
                                            'heroicon-arrow-path',
                                            'danger',
                                        ),
                                    ]),
                                    slot('hintActions', [
                                        button('What is this?', {
                                            trigger: 'link',
                                            url: '#',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        textInput(
                            'quantity',
                            'Quantity',
                            { type: 'integer', minValue: 0, step: 1 },
                            {
                                schema: [
                                    slot('prefixActions', [
                                        button('Max', {
                                            color: 'gray',
                                            size: 'sm',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                        select(
                            'team',
                            'Team',
                            {
                                searchable: true,
                                options: options({
                                    design: 'Design',
                                    platform: 'Platform',
                                    growth: 'Growth',
                                }),
                            },
                            {
                                schema: [
                                    slot('suffixActions', [
                                        iconButton(
                                            'Create team',
                                            'heroicon-plus',
                                            'primary',
                                        ),
                                    ]),
                                ],
                            },
                        ),
                        select(
                            'assignee',
                            'Assignee',
                            {
                                options: options({
                                    ada: 'Ada Lovelace',
                                    grace: 'Grace Hopper',
                                }),
                                prefixIcon: 'heroicon-user',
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
                        checkbox(
                            'notify',
                            'Notify the assignee by email',
                            {},
                            {
                                schema: [
                                    slot('hintActions', [
                                        button('Preview email', {
                                            trigger: 'link',
                                            icon: 'heroicon-eye',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                    ],
                    {
                        search: '',
                        url: 'hooks.example.com/filament',
                        secret: 'whsec_3fA9kLm2pQ7',
                        quantity: 4,
                        team: 'platform',
                        assignee: null,
                        notify: true,
                    },
                    { schemaLayout: { columns: { default: 1, lg: 2 } } },
                ),
            ]}
        />
    ),
}

/** Settings with headers beside their fields, footer actions and a danger zone. */
export const SettingsPage: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        section(
                            {
                                heading: 'Workspace',
                                description:
                                    'How your workspace appears to members and guests.',
                                aside: true,
                            },
                            [
                                textInput('name', 'Name', { required: true }),
                                textInput('subdomain', 'Address', {
                                    prefix: 'https://',
                                    suffix: '.acme.app',
                                }),
                                select('timezone', 'Time zone', {
                                    searchable: true,
                                    options: options({
                                        'Europe/London': 'London',
                                        'Europe/Paris': 'Paris',
                                        'America/New_York': 'New York',
                                    }),
                                }),
                            ],
                        ),
                        section(
                            {
                                heading: 'Notifications',
                                description: 'What we email you about.',
                                aside: true,
                            },
                            [
                                checkbox(
                                    'mentions',
                                    'When someone mentions me',
                                ),
                                checkbox(
                                    'assignments',
                                    'When I am assigned a task',
                                ),
                                checkbox('digest', 'A weekly summary', {
                                    helperText: 'Sent every Monday at 9am.',
                                }),
                            ],
                        ),
                        section(
                            {
                                heading: 'Danger zone',
                                description: 'These actions cannot be undone.',
                                aside: true,
                                icon: 'heroicon-exclamation-triangle',
                                iconColor: 'danger',
                            },
                            [
                                confirmedButton(
                                    'Delete workspace',
                                    'deleteWorkspace',
                                    {
                                        heading: 'Delete Acme?',
                                        description:
                                            'All 24 projects, their files and history will be deleted.',
                                        submitActionLabel: 'Delete workspace',
                                    },
                                    { color: 'danger', outlined: true },
                                ),
                            ],
                        ),
                    ],
                    {
                        name: 'Acme',
                        subdomain: 'acme',
                        timezone: 'Europe/London',
                        mentions: true,
                        assignments: true,
                        digest: false,
                    },
                    { submitActionLabel: 'Save settings' },
                ),
            ]}
        />
    ),
}

/** A read-only record with header actions, grouped entries and related records. */
export const RecordView: Story = {
    render: () => (
        <SchemaStory
            wide
            layout={{ columns: { default: 1, lg: 3 } }}
            schema={[
                section(
                    {
                        heading: 'Invoice #3021',
                        description: 'Issued 1 December 2026',
                    },
                    [
                        slot('afterHeader', [
                            button('Download PDF', {
                                color: 'gray',
                                icon: 'heroicon-arrow-down-tray',
                            }),
                            button('Send reminder', {
                                icon: 'heroicon-envelope',
                            }),
                            actionGroup('More', [
                                button('Duplicate', {
                                    icon: 'heroicon-document-duplicate',
                                }),
                                button('Void', {
                                    icon: 'heroicon-x-circle',
                                    color: 'danger',
                                }),
                            ]),
                        ]),
                        textEntry('Customer', 'Globex Corporation', {
                            weight: 'medium',
                        }),
                        textEntry('Status', null, {
                            badge: true,
                            items: [
                                entryItem('Overdue', {
                                    color: 'danger',
                                    icon: 'heroicon-clock',
                                }),
                            ],
                        }),
                        textEntry('Amount due', null, {
                            size: 'lg',
                            weight: 'semibold',
                            items: [
                                entryItem('4999.00', {
                                    currency: 'USD',
                                    numberLocale: 'en',
                                }),
                            ],
                        }),
                        textEntry('Due', '15 December 2026'),
                    ],
                    {
                        columnSpan: { default: 1, lg: 2 },
                        schemaLayout: { columns: { default: 1, md: 2 } },
                    },
                ),
                section(
                    { heading: 'Customer', compact: true, secondary: true },
                    [
                        textEntry('Contact', 'Hank Scorpio'),
                        textEntry('Email', 'hank@globex.example', {
                            copyable: true,
                            icon: 'heroicon-envelope',
                        }),
                        textEntry('Tags', null, {
                            badge: true,
                            items: [
                                entryItem('Enterprise', { color: 'primary' }),
                                entryItem('EU', { color: 'gray' }),
                            ],
                        }),
                    ],
                ),
            ]}
        />
    ),
}

/** A create form with columns, cards, a repeater and an upload, after a rejected submission. */
export const CreateForm: Story = {
    parameters: {
        server: rejectWith(
            {
                name: 'The name has already been taken.',
                'tasks.kickoff.title': 'Every task needs a title.',
            },
            ['Fix 2 errors to create the project.'],
        ),
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        section(
                            { heading: 'Details' },
                            [
                                textInput('name', 'Project name', {
                                    required: true,
                                }),
                                select('owner', 'Owner', {
                                    options: options({
                                        ada: 'Ada Lovelace',
                                        grace: 'Grace Hopper',
                                    }),
                                }),
                                textInput(
                                    'budget',
                                    'Budget',
                                    {
                                        type: 'numeric',
                                        prefix: '$',
                                        inlinePrefix: true,
                                    },
                                    { columnSpan: { default: 1, md: 'full' } },
                                ),
                            ],
                            {
                                schemaLayout: {
                                    columns: { default: 1, md: 2 },
                                },
                            },
                        ),
                        section({ heading: 'Visibility' }, [
                            radio('visibility', 'Who can see this project?', {
                                hiddenLabel: true,
                                cards: true,
                                columns: { default: 1, md: 3 },
                                options: options({
                                    private: 'Private',
                                    team: 'Team',
                                    public: 'Public',
                                }),
                                descriptions: {
                                    private: 'Only you.',
                                    team: 'Everyone in Acme.',
                                    public: 'Anyone with the link.',
                                },
                            }),
                        ]),
                        section(
                            {
                                heading: 'Tasks',
                                description:
                                    'Add the first few tasks. You can add more later.',
                            },
                            [
                                repeater(
                                    'tasks',
                                    'Tasks',
                                    ['kickoff'],
                                    (path) => [
                                        textInput(`${path}.title`, 'Title', {
                                            required: true,
                                        }),
                                        textInput(`${path}.due`, 'Due', {
                                            placeholder: 'Next Friday',
                                        }),
                                    ],
                                    {
                                        props: {
                                            hiddenLabel: true,
                                            addActionLabel: 'Add task',
                                            simple: false,
                                            grid: { md: 1 },
                                        },
                                        defaults: { title: '', due: '' },
                                    },
                                ),
                            ],
                        ),
                        section({ heading: 'Brief' }, [
                            component(
                                'file-upload',
                                fileUploadProps('brief', 'Brief', {
                                    hiddenLabel: true,
                                    acceptedFileTypes: ['application/pdf'],
                                    helperText: 'A PDF, up to 12 MB.',
                                }),
                            ),
                        ]),
                    ],
                    {
                        name: 'Website redesign',
                        owner: 'ada',
                        budget: 24000,
                        visibility: 'team',
                        tasks: ['kickoff'],
                        'tasks.kickoff.title': '',
                        'tasks.kickoff.due': '',
                        brief: null,
                    },
                    { submitActionLabel: 'Create project' },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Create project' }),
        )
    },
}
