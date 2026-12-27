import type { RadioFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    component,
    form,
    options,
    radio,
    radioProps,
    SchemaStory,
} from './support/schema'
import { rejectWith } from './support/server'

const plans = options({
    starter: 'Starter',
    team: 'Team',
    business: 'Business',
})

const planDescriptions = {
    starter: 'Up to 3 projects and 1 GB of storage.',
    team: 'Unlimited projects, 50 GB of storage and shared workspaces.',
    business: 'Everything in Team, with SSO and audit logs.',
}

const meta = {
    title: 'Fields/Radio',
    args: radioProps('plan', 'Plan', {
        options: plans,
        descriptions: planDescriptions,
        helperText: 'You can change plans at any time.',
    }),
    argTypes: {
        gridDirection: { control: 'inline-radio', options: ['column', 'row'] },
    },
    render: (props) => (
        <SchemaStory
            schema={[form([component('radio', props)], { plan: 'team' })]}
        />
    ),
} satisfies Meta<RadioFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** Turn on `cards` or `inline`, or set `columns`, in Controls. */
export const Playground: Story = {}

export const Layouts: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        radio('stacked', 'Stacked', { options: plans }),
                        radio('inline', 'Inline', {
                            options: plans,
                            inline: true,
                        }),
                        radio('described', 'With descriptions', {
                            options: plans,
                            descriptions: planDescriptions,
                        }),
                        radio('columns', 'In columns', {
                            options: options({
                                daily: 'Daily',
                                weekly: 'Weekly',
                                monthly: 'Monthly',
                                quarterly: 'Quarterly',
                                yearly: 'Yearly',
                                never: 'Never',
                            }),
                            columns: { default: 2, md: 3 },
                        }),
                    ],
                    {
                        stacked: 'starter',
                        inline: 'team',
                        described: 'business',
                        columns: 'weekly',
                    },
                ),
            ]}
        />
    ),
}

/** `cards` draws each option as a selectable card. */
export const Cards: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        radio('plan', 'Plan', {
                            options: plans,
                            descriptions: planDescriptions,
                            cards: true,
                            columns: { default: 1, md: 3 },
                        }),
                        radio('visibility', 'Visibility', {
                            options: options({
                                private: 'Private',
                                workspace: 'Workspace',
                                public: 'Public',
                            }),
                            descriptions: {
                                private: 'Only you can see this project.',
                                workspace:
                                    'Everyone in Acme can see this project.',
                                public: 'Anyone with the link can see this project.',
                            },
                            cards: true,
                        }),
                    ],
                    { plan: 'team', visibility: 'workspace' },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    parameters: {
        server: rejectWith({ plan: 'Choose a plan to continue.' }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        radio('plan', 'Plan', {
                            options: plans,
                            required: true,
                            inline: true,
                        }),
                        radio('locked', 'Billing cycle', {
                            options: options({
                                monthly: 'Monthly',
                                yearly: 'Yearly',
                            }),
                            disabled: true,
                            inline: true,
                        }),
                        radio('partial', 'Region', {
                            options: [
                                { value: 'eu', label: 'Europe' },
                                { value: 'us', label: 'United States' },
                                {
                                    value: 'ap',
                                    label: 'Asia Pacific (coming soon)',
                                    disabled: true,
                                },
                            ],
                        }),
                    ],
                    { plan: null, locked: 'yearly', partial: 'eu' },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}
