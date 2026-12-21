import type { ToggleFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { capitalize, colors, textControls } from './support/layout'
import {
    component,
    form,
    SchemaStory,
    toggle,
    toggleProps,
} from './support/schema'
import { rejectWith } from './support/server'

const meta = {
    title: 'Fields/Toggle',
    args: toggleProps('notifications', 'Email notifications', {
        helperText: 'Receive workspace activity by email.',
    }),
    argTypes: textControls('onIcon', 'offIcon'),
    render: (props) => (
        <SchemaStory
            schema={[
                form(
                    [component('toggle', props)],
                    { notifications: false },
                    {
                        submitActionLabel: null,
                    },
                ),
            ]}
        />
    ),
} satisfies Meta<ToggleFieldProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const ColorsAndIcons: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    colors.map((color) =>
                        toggle(color, capitalize(color), {
                            onColor: color,
                            offColor: 'danger',
                            onIcon: 'heroicon-m-check',
                            offIcon: 'heroicon-m-x-mark',
                        }),
                    ),
                    Object.fromEntries(colors.map((color) => [color, true])),
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}

export const LabelLayouts: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggle('inline', 'Weekly summary', {
                            helperText: 'A summary of workspace activity.',
                        }),
                        toggle('stacked', 'Security alerts', {
                            inline: false,
                        }),
                        toggle('inlineLabel', 'Two-factor authentication', {
                            inlineLabel: true,
                        }),
                        toggle('hiddenLabel', 'Public profile', {
                            hiddenLabel: true,
                            helperText:
                                'The switch still has an accessible name.',
                        }),
                        toggle(
                            'longLabel',
                            'Send a weekly summary of every project I follow, including archived projects with new activity',
                        ),
                    ],
                    {
                        inline: true,
                        stacked: false,
                        inlineLabel: true,
                        hiddenLabel: false,
                        longLabel: true,
                    },
                    { submitActionLabel: null },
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
                        toggle('terms', 'Accept workspace terms', {
                            required: true,
                        }),
                        toggle('locked', 'Managed security', {
                            disabled: true,
                        }),
                        toggle('lockedOff', 'Disabled and off', {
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

export const OffColors: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggle('unset', 'Default'),
                        toggle('gray', 'Gray', { offColor: 'gray' }),
                        toggle('danger', 'Danger', { offColor: 'danger' }),
                    ],
                    { unset: false, gray: false, danger: false },
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
}
