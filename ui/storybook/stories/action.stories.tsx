import type { ActionProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    button,
    component,
    confirmedButton,
    methodButton,
    inline,
    row,
    SchemaStory,
} from './support/schema'
import { delay, type MethodRequest, methodsUrl } from './support/server'

const triggers = ['button', 'link', 'iconButton', 'badge'] as const
const sizes = ['xs', 'sm', 'md', 'lg', 'xl'] as const

const meta = {
    title: 'Actions/Action',
    args: {
        label: 'Publish',
        trigger: 'button',
        icon: 'heroicon-paper-airplane',
        color: 'primary',
        size: 'md',
        outlined: false,
        disabled: false,
        hiddenLabel: false,
        iconPosition: 'before',
        iconSize: 'md',
        tooltip: null,
        badge: null,
        badgeColor: null,
        action: { method: 'action', writing: true },
    },
    argTypes: {
        ...textControls('icon', 'tooltip', 'badge'),
        trigger: { control: 'inline-radio', options: triggers },
        color: { control: 'select', options: colors },
        badgeColor: { control: 'select', options: [null, ...colors] },
        size: { control: 'inline-radio', options: sizes },
        iconPosition: { control: 'inline-radio', options: ['before', 'after'] },
        iconSize: { control: 'inline-radio', options: ['sm', 'md', 'lg'] },
        labeledFrom: {
            control: 'select',
            options: [undefined, 'sm', 'md', 'lg', 'xl', '2xl'],
        },
    },
    render: (props) => (
        <SchemaStory
            layout={inline}
            schema={[component('button', props, { key: 'actions.publish' })]}
        />
    ),
} satisfies Meta<ActionProps>

export default meta
type Story = StoryObj<typeof meta>

/**
 * A schema `button`, as an action sends it. Clicking runs its method on the
 * story's server, which takes a moment, so the pending state shows.
 */
export const Playground: Story = {}

export const LostResponse: Story = {
    args: { retryable: true },
    parameters: {
        server: async ({ method, arguments: args }: MethodRequest) =>
            method === 'actionResult'
                ? { result: { id: args.requestId, outcome: 'success' } }
                : { result: null, outcome: 'unknown' },
    },
}

export const Notifications: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                methodButton('Publish', 'publish', {
                    successNotification: {
                        title: 'Published',
                        body: 'Your post is live.',
                    },
                }),
                methodButton('Import', 'import', {
                    color: 'gray',
                    successNotification: {
                        id: 'import',
                        title: 'Three rows skipped',
                        body: {
                            html: '<a href="#results">Review the results</a> before trying again.',
                            plain: 'Review the results before trying again.',
                        },
                        status: 'warning',
                        color: 'warning',
                        persistent: true,
                    },
                }),
            ]}
        />
    ),
}

/**
 * A notification's buttons open a URL, dispatch a browser event or run an
 * action on a page. Unship succeeds and closes the popup; Refund fails and
 * keeps it open.
 */
export const NotificationButtons: Story = {
    parameters: {
        server: async ({ method, component }: MethodRequest) => {
            await delay()
            if (method !== 'filament:notificationAction')
                return { result: null }
            return component === 'refund'
                ? {
                      result: null,
                      outcome: 'failure',
                      message: 'Refunds are closed for this order.',
                  }
                : {
                      result: null,
                      feedback: { successNotificationTitle: 'Order unshipped' },
                  }
        },
    },
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                methodButton('Ship', 'ship', {
                    successNotification: {
                        title: 'Order shipped',
                        body: 'Ada Lovelace ordered 3 products.',
                        status: 'success',
                        persistent: true,
                        actions: [
                            {
                                name: 'view',
                                label: 'View order',
                                trigger: 'button',
                                size: 'sm',
                                url: '#order',
                            },
                            {
                                name: 'unship',
                                label: 'Unship',
                                trigger: 'link',
                                size: 'sm',
                                color: 'gray',
                                page: { url: methodsUrl, action: 'unship' },
                                close: true,
                            },
                            {
                                name: 'refund',
                                label: 'Refund',
                                trigger: 'link',
                                size: 'sm',
                                color: 'danger',
                                page: { url: methodsUrl, action: 'refund' },
                            },
                        ],
                    },
                }),
            ]}
        />
    ),
}

/**
 * A failure shows the handler's message. Partial success and an unknown
 * outcome stay open and keep the action blocked until the page reloads.
 */
export const Outcomes: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                methodButton('Place order', 'refuse'),
                methodButton('Send receipt', 'partial', { color: 'gray' }),
                confirmedButton('Deliver', 'deliver', {
                    heading: 'Deliver order?',
                    submitActionLabel: 'Deliver',
                }),
            ]}
        />
    ),
    parameters: {
        server: async ({ component }: MethodRequest) =>
            component === 'actions.refuse'
                ? {
                      result: null,
                      outcome: 'failure',
                      message: 'Order not saved.',
                  }
                : component === 'actions.partial'
                  ? {
                        result: null,
                        outcome: 'partialSuccess',
                        message: 'Order saved. Receipt not sent.',
                    }
                  : {
                        result: null,
                        outcome: 'unknown',
                        message: 'Order saved. Receipt delivery unknown.',
                    },
    },
}

/** The same action drawn as each `trigger`. */
export const Triggers: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={triggers.map((trigger) =>
                button('Edit', {
                    trigger,
                    icon: 'heroicon-pencil-square',
                    tooltip: trigger === 'iconButton' ? 'Edit project' : null,
                }),
            )}
        />
    ),
}

export const Colors: Story = {
    render: () => (
        <SchemaStory
            schema={triggers.map((trigger) =>
                row(
                    trigger,
                    colors.map((color) =>
                        button(color, {
                            trigger,
                            color,
                            icon: 'heroicon-star',
                        }),
                    ),
                ),
            )}
        />
    ),
}

export const Outlined: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={colors.map((color) =>
                button(color, { color, outlined: true }),
            )}
        />
    ),
}

export const Sizes: Story = {
    render: () => (
        <SchemaStory
            schema={(['button', 'iconButton', 'link'] as const).map((trigger) =>
                row(
                    trigger,
                    sizes.map((size) =>
                        button(`Size ${size}`, {
                            trigger,
                            size,
                            icon: 'heroicon-plus',
                        }),
                    ),
                ),
            )}
        />
    ),
}

export const IconPlacement: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                button('New invoice', { icon: 'heroicon-plus' }),
                button('Next step', {
                    icon: 'heroicon-arrow-right',
                    iconPosition: 'after',
                    color: 'gray',
                }),
                button('Download', {
                    icon: 'heroicon-arrow-down-tray',
                    hiddenLabel: true,
                    color: 'gray',
                    tooltip: 'Download',
                }),
                button('Settings', {
                    trigger: 'iconButton',
                    icon: 'heroicon-cog-6-tooth',
                    iconSize: 'lg',
                }),
                button('Filters', {
                    icon: 'heroicon-funnel',
                    labeledFrom: 'md',
                    color: 'gray',
                }),
            ]}
        />
    ),
}

/** A count on the action, such as unread notifications or active filters. */
export const WithBadges: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                button('Notifications', {
                    trigger: 'iconButton',
                    icon: 'heroicon-bell',
                    badge: 3,
                    badgeColor: 'danger',
                }),
                button('Filters', {
                    icon: 'heroicon-funnel',
                    color: 'gray',
                    badge: 2,
                }),
                button('Inbox', {
                    trigger: 'link',
                    badge: 'New',
                    badgeColor: 'success',
                }),
            ]}
        />
    ),
}

export const Disabled: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={triggers.map((trigger) =>
                button('Archive', {
                    trigger,
                    icon: 'heroicon-archive-box',
                    disabled: true,
                    tooltip: 'Only owners can archive projects.',
                }),
            )}
        />
    ),
}

/** Buttons that run a method show their pending state until the server answers. */
export const Pending: Story = {
    parameters: {
        server: async () => {
            await delay(2500)
            return { result: null }
        },
    },
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                methodButton('Sync now', 'sync', {
                    icon: 'heroicon-arrow-path',
                }),
                methodButton('Recalculate', 'recalculate', { color: 'gray' }),
                methodButton('Refresh', 'refresh', {
                    trigger: 'iconButton',
                    icon: 'heroicon-arrow-path',
                }),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Sync now' }))
    },
}

export const BackgroundWork: Story = {
    parameters: {
        server: async ({ method }: MethodRequest) => {
            await delay()
            return method === 'actionResult'
                ? { result: { id: 'sync-1', outcome: 'success' } }
                : { result: null, outcome: 'accepted', requestId: 'sync-1' }
        },
    },
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                methodButton('Sync projects', 'sync', {
                    action: { method: 'action', writing: true },
                }),
            ]}
        />
    ),
}

/** `requiresConfirmation` opens a modal before running the method. */
export const RequiresConfirmation: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                confirmedButton(
                    'Delete project',
                    'delete',
                    {
                        heading: 'Delete project?',
                        description:
                            'The project and its 24 tasks will be deleted. This cannot be undone.',
                        submitActionLabel: 'Delete',
                        icon: 'heroicon-trash',
                    },
                    { color: 'danger', icon: 'heroicon-trash' },
                ),
                confirmedButton('Publish', 'publish', {
                    heading: 'Publish this revision?',
                    description: 'Everyone in the workspace will see it.',
                    submitActionLabel: 'Publish',
                }),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(
            canvas.getByRole('button', { name: 'Delete project' }),
        )
    },
}

export const Links: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                button('View invoice', { trigger: 'link', url: '#invoice' }),
                button('Documentation', {
                    trigger: 'link',
                    url: 'https://filamentphp.com',
                    openUrlInNewTab: true,
                    icon: 'heroicon-arrow-top-right-on-square',
                    iconPosition: 'after',
                    color: 'gray',
                }),
                button('Open dashboard', {
                    url: '#dashboard',
                    icon: 'heroicon-home',
                }),
            ]}
        />
    ),
}
