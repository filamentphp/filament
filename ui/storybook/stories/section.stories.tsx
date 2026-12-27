import type { SectionProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    actionGroup,
    button,
    component,
    form,
    section,
    SchemaStory,
    select,
    slot,
    text,
    textInput,
    textEntry,
    options,
} from './support/schema'

const billingFields = () => [
    textInput('email', 'Billing email', { type: 'email' }),
    textInput('reference', 'Purchase order reference'),
    select('country', 'Country', {
        options: options({
            gb: 'United Kingdom',
            us: 'United States',
            de: 'Germany',
        }),
    }),
]

const billingState = {
    email: 'billing@example.com',
    reference: 'ACME-2048',
    country: 'gb',
}

const meta = {
    title: 'Layout/Section',
    args: {
        heading: 'Billing',
        description: 'Choose where invoices are sent.',
        label: null,
        headingLevel: 'h2',
        icon: null,
        iconColor: null,
        iconSize: 'lg',
        aside: false,
        contentBefore: false,
        compact: false,
        secondary: false,
        divided: false,
        contained: true,
        collapsible: false,
        collapsed: false,
    },
    argTypes: {
        ...textControls('heading', 'description', 'label', 'icon'),
        iconColor: { control: 'select', options: [null, ...colors] },
        iconSize: { control: 'inline-radio', options: ['sm', 'md', 'lg'] },
        headingLevel: { control: 'inline-radio', options: ['h2', 'h3', 'h4'] },
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [component('section', props, { schema: billingFields() })],
                    billingState,
                ),
            ]}
        />
    ),
} satisfies Meta<SectionProps>

export default meta
type Story = StoryObj<typeof meta>

/** A card around fields, with a header. Change its presentation in Controls. */
export const Playground: Story = {}

export const Variants: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    { heading: 'Contained', description: 'The default card.' },
                    [text('Sections draw a card around their content.')],
                ),
                section(
                    {
                        heading: 'Secondary',
                        description: 'A quieter background.',
                        secondary: true,
                    },
                    [text('For supporting content beside the main form.')],
                ),
                section(
                    {
                        heading: 'Compact',
                        description: 'Less padding.',
                        compact: true,
                    },
                    [text('For dense layouts such as sidebars.')],
                ),
                section(
                    {
                        heading: 'Uncontained',
                        description: 'No card, only the header.',
                        contained: false,
                    },
                    [text('Groups content without another surface.')],
                ),
                section({}, [
                    text('A section without a heading keeps only its content.'),
                ]),
            ]}
        />
    ),
}

export const WithIcons: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    {
                        heading: 'Security',
                        description:
                            'Passwords, two-factor authentication and sessions.',
                        icon: 'heroicon-shield-check',
                        iconColor: 'success',
                    },
                    [text('Two-factor authentication is on for every member.')],
                ),
                section(
                    {
                        heading: 'Danger zone',
                        description: 'Irreversible actions for this workspace.',
                        icon: 'heroicon-exclamation-triangle',
                        iconColor: 'danger',
                        iconSize: 'md',
                    },
                    [
                        text(
                            'Deleting the workspace removes every project and file.',
                        ),
                    ],
                ),
            ]}
        />
    ),
}

/** Actions in the header (`afterHeader`) and footer (`footer`) slots. */
export const WithActions: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        section(
                            {
                                heading: 'Billing',
                                description: 'Choose where invoices are sent.',
                            },
                            [
                                slot('afterHeader', [
                                    button('View invoices', {
                                        trigger: 'link',
                                        url: '#invoices',
                                    }),
                                    actionGroup('More', [
                                        button('Download all', {
                                            icon: 'heroicon-arrow-down-tray',
                                        }),
                                        button('Change plan', {
                                            icon: 'heroicon-arrows-right-left',
                                        }),
                                    ]),
                                ]),
                                ...billingFields(),
                                slot('footer', [
                                    button('Cancel', { color: 'gray' }),
                                    button('Save billing', { submit: true }),
                                ]),
                            ],
                        ),
                    ],
                    billingState,
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}

/** `aside` puts the header beside the content on wide screens, as settings pages often do. */
export const Aside: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        section(
                            {
                                heading: 'Profile',
                                description:
                                    'This information is shown to everyone in the workspace.',
                                aside: true,
                            },
                            [
                                textInput('name', 'Name'),
                                textInput('title', 'Job title'),
                            ],
                        ),
                        section(
                            {
                                heading: 'Billing',
                                description: 'Choose where invoices are sent.',
                                aside: true,
                            },
                            billingFields(),
                        ),
                    ],
                    { name: 'Ada Lovelace', title: 'Analyst', ...billingState },
                ),
            ]}
        />
    ),
}

export const Collapsible: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    {
                        heading: 'Shipping address',
                        description: 'Open by default.',
                        collapsible: true,
                    },
                    [textEntry('Address', '12 Analytical Row, London')],
                ),
                section(
                    {
                        heading: 'Advanced settings',
                        description: 'Collapsed until the user opens it.',
                        collapsible: true,
                        collapsed: true,
                    },
                    [text('Webhooks, API limits and data retention.')],
                ),
            ]}
        />
    ),
}

/** `divided` draws a rule between the components in the content. */
export const Divided: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section({ heading: 'Plan', divided: true }, [
                    textEntry('Plan', 'Team', { inlineLabel: true }),
                    textEntry('Seats', '12 of 20', { inlineLabel: true }),
                    textEntry('Renews', '1 February 2027', {
                        inlineLabel: true,
                    }),
                ]),
            ]}
        />
    ),
}

/** Sections in a grid, with one spanning both columns. */
export const Columns: Story = {
    render: () => (
        <SchemaStory
            wide
            layout={{ columns: { default: 1, lg: 2 } }}
            schema={[
                section({ heading: 'Customer', compact: true }, [
                    textEntry('Name', 'Ada Lovelace'),
                    textEntry('Email', 'ada@example.com'),
                ]),
                section({ heading: 'Order', compact: true }, [
                    textEntry('Number', '#3021'),
                    textEntry('Total', '$1,250.00'),
                ]),
                section(
                    { heading: 'Notes', compact: true, secondary: true },
                    [text('Deliver after 10am. Leave with reception.')],
                    { columnSpan: { default: 1, lg: 'full' } },
                ),
            ]}
        />
    ),
}
