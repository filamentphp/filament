import type { EmptyStateProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    button,
    component,
    emptyState,
    SchemaStory,
    section,
    slot,
} from './support/schema'

const footer = () => [
    button('New project', { icon: 'heroicon-plus' }),
    button('Import', { color: 'gray', icon: 'heroicon-arrow-up-tray' }),
]

const meta = {
    title: 'Layout/Empty state',
    args: {
        heading: 'No projects yet',
        description:
            'Create your first project to start tracking work with your team.',
        headingLevel: 'h2',
        icon: 'heroicon-folder-plus',
        iconColor: 'primary',
        iconSize: 'lg',
        compact: false,
        contained: true,
    },
    argTypes: {
        ...textControls('description', 'icon'),
        iconColor: { control: 'select', options: colors },
        iconSize: { control: 'inline-radio', options: ['sm', 'md', 'lg'] },
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                component('empty-state', props, {
                    schema: [slot('footer', footer())],
                }),
            ]}
        />
    ),
} satisfies Meta<EmptyStateProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Variants: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                emptyState('No invoices', {
                    description:
                        'Invoices appear here once a billing period ends.',
                    icon: 'heroicon-document-text',
                    iconColor: 'gray',
                }),
                emptyState(
                    'No results for “quarterly report”',
                    {
                        description:
                            'Try another search, or clear the filters.',
                        icon: 'heroicon-magnifying-glass',
                        compact: true,
                    },
                    [button('Clear filters', { color: 'gray' })],
                ),
                emptyState('Nothing to review', {
                    description: 'You are all caught up.',
                    icon: 'heroicon-check-circle',
                    iconColor: 'success',
                    contained: false,
                }),
            ]}
        />
    ),
}

/** An uncontained empty state inside a section, where the section owns the card. */
export const InSection: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    {
                        heading: 'Members',
                        description: 'People with access to this workspace.',
                    },
                    [
                        slot('afterHeader', [
                            button('Invite', { icon: 'heroicon-user-plus' }),
                        ]),
                        emptyState('No members yet', {
                            description:
                                'Invite teammates to collaborate on projects.',
                            icon: 'heroicon-user-group',
                            contained: false,
                        }),
                    ],
                ),
            ]}
        />
    ),
}
