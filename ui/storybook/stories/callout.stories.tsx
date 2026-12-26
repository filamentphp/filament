import type { CalloutProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    button,
    component,
    form,
    SchemaStory,
    slot,
    text,
} from './support/schema'
import type { Server } from './support/server'

const meta = {
    title: 'Layout/Callout',
    args: {
        heading: 'Scheduled maintenance',
        description:
            'Save your work before the maintenance window starts at 10 PM.',
        headingLevel: 'h2',
        status: 'info',
        icon: null,
        iconColor: null,
        iconSize: 'lg',
    },
    argTypes: {
        ...textControls('heading', 'description', 'icon'),
        status: {
            control: 'select',
            options: [null, 'info', 'success', 'warning', 'danger'],
        },
        color: { control: 'select', options: [null, ...colors] },
        iconColor: { control: 'select', options: [null, ...colors] },
        iconSize: { control: 'inline-radio', options: ['sm', 'md', 'lg'] },
        headingLevel: { control: 'inline-radio', options: ['h2', 'h3', 'h4'] },
    },
    render: (props) => (
        <SchemaStory wide schema={[component('callout', props)]} />
    ),
} satisfies Meta<CalloutProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Variants: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                component('callout', {
                    heading: 'Automatic backups',
                    description:
                        'We back up your workspace every night at midnight.',
                    status: 'info',
                }),
                component('callout', {
                    heading: 'Backup complete',
                    description: null,
                    status: 'success',
                }),
                component('callout', {
                    heading: 'Storage almost full',
                    description: 'You have 2 GB remaining on your plan.',
                    status: 'warning',
                }),
                component('callout', {
                    heading: 'Backup failed',
                    description:
                        'Reconnect your storage account and try again.',
                    status: 'danger',
                }),
                component('callout', {
                    heading: null,
                    description:
                        'Keep a local copy before you delete a backup.',
                    status: 'warning',
                    color: null,
                }),
                component('callout', {
                    heading: 'Keyboard shortcut',
                    description: {
                        html: 'Press <strong>?</strong> to see all shortcuts.',
                        plain: 'Press ? to see all shortcuts.',
                    },
                    color: 'indigo',
                    icon: 'heroicon-o-light-bulb',
                    iconColor: 'indigo',
                    iconSize: 'md',
                }),
            ]}
        />
    ),
}

const reminder = component(
    'callout',
    {
        heading: 'Back up your workspace',
        description:
            'Save a copy of your projects and files before the next update.',
        status: 'warning',
    },
    {
        key: 'form.backup',
        schema: [
            component(
                'slot',
                { slot: 'footer' },
                {
                    schemaLayout: { alignment: 'between' },
                    schema: [
                        text('Last backup: 8 days ago'),
                        button(
                            'Back up now',
                            {
                                size: 'sm',
                                action: { method: 'action', writing: true },
                            },
                            { key: 'form.backup.footer.save' },
                        ),
                    ],
                },
            ),
            slot('controls', [
                button(
                    'Dismiss',
                    {
                        icon: 'heroicon-x-mark',
                        trigger: 'iconButton',
                        color: 'gray',
                        action: { method: 'action', writing: true },
                    },
                    { key: 'form.backup.controls.dismiss' },
                ),
            ]),
        ],
    },
)

const feedback = component('callout', {
    heading: 'Backup complete',
    description: 'Your projects and files are up to date.',
    status: 'success',
    extraAttributes: { role: 'status' },
})
const reset = button(
    'Show reminder',
    { action: { method: 'action', writing: true } },
    { key: 'form.reminder' },
)

/** Run the backup or dismiss the reminder. Only the result is a live region. */
export const ActionsAndFeedback: Story = {
    parameters: {
        server: (({ component }) => {
            if (component === 'form.reminder')
                return { result: null, schema: [reminder] }
            return {
                result: null,
                schema:
                    component === 'form.backup.footer.save'
                        ? [feedback, reset]
                        : [reset],
            }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[form([reminder], {}, { submitActionLabel: null })]}
        />
    ),
}
