import type { ActionGroupProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    actionGroup,
    button,
    component,
    confirmedButton,
    inline,
    SchemaStory,
} from './support/schema'

const projectActions = (key = 'project') => [
    button('View', { icon: 'heroicon-eye', url: '#view' }),
    button('Edit', { icon: 'heroicon-pencil-square', url: '#edit' }),
    button('Duplicate', { icon: 'heroicon-document-duplicate' }),
    actionGroup(
        'Danger zone',
        [
            button('Archive', {
                icon: 'heroicon-archive-box',
                color: 'warning',
            }),
            {
                ...confirmedButton(
                    'Delete',
                    'delete',
                    {
                        heading: 'Delete project?',
                        description: 'This cannot be undone.',
                        submitActionLabel: 'Delete',
                    },
                    { icon: 'heroicon-trash', color: 'danger' },
                ),
                key: `${key}.delete`,
            },
        ],
        { dropdown: false },
    ),
]

const meta = {
    title: 'Actions/Action group',
    args: {
        label: 'Actions',
        trigger: 'iconButton',
        icon: null,
        color: 'gray',
        size: 'md',
        tooltip: 'More actions',
        disabled: false,
        buttonGroup: false,
        dropdown: true,
        dropdownPlacement: 'bottom-start',
        dropdownWidth: null,
    },
    argTypes: {
        ...textControls('icon', 'tooltip'),
        trigger: {
            control: 'inline-radio',
            options: ['iconButton', 'button', 'link', 'badge'],
        },
        color: { control: 'select', options: colors },
        dropdownPlacement: {
            control: 'select',
            options: [
                'auto',
                'bottom-start',
                'bottom-end',
                'top-start',
                'top-end',
                'left',
                'right',
            ],
        },
        dropdownWidth: {
            control: 'select',
            options: [null, 'xs', 'sm', 'md', 'lg'],
        },
    },
    render: (props) => (
        <SchemaStory
            layout={inline}
            schema={[
                component('action-group', props, { schema: projectActions() }),
            ]}
        />
    ),
} satisfies Meta<ActionGroupProps>

export default meta
type Story = StoryObj<typeof meta>

/** A dropdown of actions, with a divided section from a nested group whose `dropdown` is off. */
export const Playground: Story = {
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Actions' }))
    },
}

/** Each trigger the group's own control can use. */
export const Triggers: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                actionGroup('More actions', projectActions()),
                actionGroup('Manage', projectActions('manage'), {
                    trigger: 'button',
                    color: 'gray',
                    icon: 'heroicon-adjustments-horizontal',
                }),
                actionGroup('Options', projectActions('options'), {
                    trigger: 'link',
                }),
                actionGroup('3 selected', projectActions('selected'), {
                    trigger: 'badge',
                    color: 'primary',
                }),
            ]}
        />
    ),
}

/** `buttonGroup` joins the actions into one segmented control. */
export const ButtonGroup: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                actionGroup(
                    'Alignment',
                    [
                        button('Align left', {
                            color: 'gray',
                            icon: 'heroicon-bars-3-bottom-left',
                            hiddenLabel: true,
                        }),
                        button('Center', {
                            color: 'gray',
                            icon: 'heroicon-bars-3',
                            hiddenLabel: true,
                        }),
                        button('Align right', {
                            color: 'gray',
                            icon: 'heroicon-bars-3-bottom-right',
                            hiddenLabel: true,
                        }),
                    ],
                    { buttonGroup: true, color: 'gray' },
                ),
                actionGroup(
                    'Range',
                    [
                        button('Day', { color: 'gray' }),
                        button('Week', { color: 'gray' }),
                        button('Month', { color: 'gray' }),
                    ],
                    { buttonGroup: true },
                ),
                actionGroup(
                    'View',
                    [
                        button('List', {
                            outlined: true,
                            icon: 'heroicon-list-bullet',
                        }),
                        button('Board', { outlined: true }),
                        button('Calendar', { outlined: true }),
                    ],
                    { buttonGroup: true },
                ),
                actionGroup(
                    'Export',
                    [
                        button('CSV', { icon: 'heroicon-arrow-down-tray' }),
                        button('Excel'),
                        button('PDF'),
                    ],
                    { buttonGroup: true },
                ),
            ]}
        />
    ),
}

/** Groups inside a dropdown open as submenus. */
export const NestedMenus: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                actionGroup(
                    'Export',
                    [
                        button('Copy link', { icon: 'heroicon-link' }),
                        actionGroup(
                            'Download as',
                            [
                                button('CSV', { icon: 'heroicon-table-cells' }),
                                button('Excel', {
                                    icon: 'heroicon-document-chart-bar',
                                }),
                                button('PDF', {
                                    icon: 'heroicon-document-text',
                                }),
                            ],
                            {
                                trigger: 'button',
                                icon: 'heroicon-arrow-down-tray',
                            },
                        ),
                        actionGroup(
                            'Share with',
                            [
                                button('Marketing'),
                                button('Finance'),
                                button('Everyone'),
                            ],
                            { trigger: 'button', icon: 'heroicon-user-group' },
                        ),
                    ],
                    {
                        trigger: 'button',
                        color: 'gray',
                        icon: 'heroicon-share',
                    },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Export' }))
    },
}
