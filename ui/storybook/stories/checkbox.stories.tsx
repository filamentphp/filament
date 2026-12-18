import type { CheckboxFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    checkbox,
    checkboxProps,
    component,
    form,
    SchemaStory,
    slot,
} from './support/schema'
import { rejectWith } from './support/server'

const meta = {
    title: 'Fields/Checkbox',
    args: checkboxProps('terms', 'I agree to the terms of service', {
        helperText: 'You can withdraw your consent at any time.',
    }),
    render: (props) => (
        <SchemaStory
            schema={[form([component('checkbox', props)], { terms: false })]}
        />
    ),
} satisfies Meta<CheckboxFieldProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Variations: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkbox(
                            'newsletter',
                            'Send me the monthly newsletter',
                        ),
                        checkbox('digest', 'Daily digest', {
                            helperText:
                                'A summary of activity in your projects, every morning.',
                        }),
                        checkbox('public', 'Public profile', { inline: false }),
                        checkbox('inlineLabel', 'Two-factor authentication', {
                            inline: false,
                            inlineLabel: true,
                        }),
                        checkbox(
                            'beta',
                            'Join the beta program',
                            {
                                hint: 'New',
                                hintColor: 'success',
                            },
                            {
                                schema: [
                                    slot('hintActions', [
                                        button('Learn more', {
                                            trigger: 'link',
                                            url: '#',
                                        }),
                                    ]),
                                ],
                            },
                        ),
                    ],
                    {
                        newsletter: true,
                        digest: false,
                        public: true,
                        inlineLabel: false,
                        beta: false,
                    },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    parameters: {
        server: rejectWith({ terms: 'You must accept the terms to continue.' }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkbox('terms', 'I agree to the terms of service', {
                            required: true,
                        }),
                        checkbox('locked', 'Managed by your organization', {
                            disabled: true,
                        }),
                        checkbox('lockedOff', 'Disabled and unchecked', {
                            disabled: true,
                        }),
                    ],
                    { terms: false, locked: true, lockedOff: false },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}
