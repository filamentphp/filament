import type { TabsProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, form, SchemaStory, text, textInput } from './support/schema'
import type { Server } from './support/server'

const billing = component(
    'tab',
    {
        label: 'Billing',
        icon: 'heroicon-o-credit-card',
        lazyLoadedBadge: true,
    },
    {
        key: 'form.settings.billing',
        schema: [textInput('email', 'Billing email')],
    },
)

const server: Server = ({ method, state }) => {
    if (method === 'getBadge')
        return {
            result: {
                props: {
                    badge: 3,
                    badgeColor: 'warning',
                    badgeTooltip: 'Overdue invoices',
                },
            },
        }
    if (method === 'filament:load') return { result: billing }
    if (state.email) return { result: null }
    return { result: null, errors: { email: 'Enter a billing email address.' } }
}

function Settings({
    props,
    more = false,
}: {
    props: TabsProps
    more?: boolean
}) {
    const schema = [
        component(
            'tab',
            { label: 'Profile', icon: 'heroicon-o-user' },
            {
                key: 'form.settings.profile',
                schemaLayout: { columns: { md: 2 } },
                schema: [
                    textInput('first_name', 'First name'),
                    textInput('last_name', 'Last name'),
                ],
            },
        ),
        {
            ...billing,
            schema: undefined,
            lazyLoaded: { target: 'schema' as const, fields: ['email'] },
        },
        component(
            'tab',
            {
                label: 'Security',
                icon: 'heroicon-o-lock-closed',
                iconPosition: more ? 'after' : 'before',
            },
            {
                key: 'form.settings.security',
                schema: [
                    textInput('password', 'New password', { type: 'password' }),
                ],
            },
        ),
        ...(more
            ? [
                  'Notifications',
                  'Members',
                  'Integrations',
                  'Activity log',
                  'API tokens',
              ].map((label) =>
                  component(
                      'tab',
                      { label },
                      {
                          key: `form.settings.${label.toLowerCase().replace(' ', '-')}`,
                          schema: [text(`${label} will appear here.`)],
                      },
                  ),
              )
            : []),
    ]
    return (
        <SchemaStory
            schema={[
                form(
                    [
                        component('tabs', props, {
                            key: 'form.settings',
                            schema,
                        }),
                    ],
                    {
                        first_name: 'Ada',
                        last_name: 'Lovelace',
                        email: '',
                        password: '',
                    },
                ),
            ]}
        />
    )
}

const meta = {
    title: 'Layout/Tabs',
    args: {
        label: 'Settings',
        activeTab: 1,
        contained: true,
        vertical: false,
        scrollable: true,
        activateTabOnFocus: false,
    },
    parameters: { server },
    render: (props) => <Settings props={props} />,
} satisfies Meta<TabsProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}
export const Vertical: Story = { args: { vertical: true, contained: false } }
export const Scrollable: Story = {
    render: (props) => <Settings props={props} more />,
}
export const Overflow: Story = { ...Scrollable, args: { scrollable: false } }
