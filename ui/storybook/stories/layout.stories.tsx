import { TenantMenu } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { MethodsUrlContext } from '../node_modules/@filament-hq/ui/react/call-method'
import { PageHeader } from '../node_modules/@filament-hq/ui/react/panel-layout'
import { SidebarNavigation } from '../node_modules/@filament-hq/ui/react/sidebar'
import {
    button,
    component,
    methodButton,
    SchemaStory,
    section,
    text,
    textInput,
    form,
} from './support/schema'
import { delay, methodsUrl, type Server } from './support/server'

const meta = {
    title: 'Layout/Other',
    render: () => <div />,
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

export const Sidebar: Story = {
    render: () => (
        <div className="story-row">
            {[false, true].map((collapsed) => (
                <aside
                    key={String(collapsed)}
                    className={
                        collapsed
                            ? 'fi-sidebar fi-main-sidebar'
                            : 'fi-sidebar fi-main-sidebar fi-sidebar-open'
                    }
                >
                    <SidebarNavigation
                        collapsed={collapsed}
                        panel={{
                            id: 'shop',
                            path: '/',
                            brandName: 'Shop',
                            navigation: [
                                {
                                    items: [
                                        {
                                            label: 'Dashboard',
                                            url: '#dashboard',
                                            active: true,
                                            icon: 'heroicon-o-home',
                                        },
                                        {
                                            label: 'Reports',
                                            url: '#reports',
                                            active: false,
                                            icon: 'heroicon-o-chart-bar',
                                        },
                                    ],
                                },
                                {
                                    label: 'Sales',
                                    icon: 'heroicon-o-shopping-cart',
                                    items: [
                                        {
                                            label: 'Orders',
                                            url: '#orders',
                                            active: false,
                                            icon: 'heroicon-o-inbox',
                                        },
                                        {
                                            label: 'Customers',
                                            url: '#customers',
                                            active: false,
                                        },
                                    ],
                                },
                                {
                                    label: 'Settings',
                                    collapsed: true,
                                    icon: 'heroicon-o-cog-6-tooth',
                                    items: [
                                        {
                                            label: 'Billing',
                                            url: '#billing',
                                            active: false,
                                        },
                                    ],
                                },
                                {
                                    label: 'Support',
                                    collapsible: false,
                                    items: [
                                        {
                                            label: 'Help center',
                                            url: '#help',
                                            active: false,
                                        },
                                    ],
                                },
                            ],
                        }}
                    />
                </aside>
            ))}
        </div>
    ),
}

export const TenantSwitcher: Story = {
    render: () => (
        <div className="fi-topbar">
            <div className="fi-topbar-start">
                <span className="fi-logo">Admin</span>
                <TenantMenu
                    current={{ name: 'Northwind Studio', label: 'Workspace' }}
                    tenants={[
                        { name: 'Café Blue', url: '#blue' },
                        { name: 'Green House', url: '#green' },
                    ]}
                    searchable
                    before={[
                        button('Settings', {
                            icon: 'heroicon-m-cog',
                            url: '#settings',
                        }),
                    ]}
                    groups={[
                        [
                            button(
                                'Create workspace',
                                { url: '#create' },
                                { key: 'create' },
                            ),
                        ],
                        [
                            button(
                                'Leave workspace',
                                { color: 'danger', url: '#leave' },
                                { key: 'leave' },
                            ),
                        ],
                    ]}
                />
            </div>
        </div>
    ),
}

export const LazyLoading: Story = {
    parameters: {
        server: (async ({ component: key }) => {
            await delay(1500)
            return {
                result: component(
                    'section',
                    { heading: 'Sales', description: null },
                    { key, schema: [text('Revenue this month: £12,640')] },
                ),
            }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'section',
                    { heading: 'Sales', description: null },
                    { key: 'sales', lazyLoaded: { target: 'schema' } },
                ),
            ]}
        />
    ),
}

const reports = {
    title: 'Reports',
    heading: 'Quarterly reports',
    subheading: 'Financial results for your team.',
    methodsUrl,
    schema: [],
}

export const HeaderActions: Story = {
    render: () => (
        <MethodsUrlContext.Provider value={methodsUrl}>
            <div className="story-stack story-wide">
                <PageHeader
                    page={{
                        ...reports,
                        headerActions: [
                            methodButton(
                                'Export reports',
                                'export',
                                {},
                                { key: 'headerActions.export' },
                            ),
                        ],
                    }}
                />
            </div>
        </MethodsUrlContext.Provider>
    ),
}

export const CustomHeader: Story = {
    render: () => (
        <MethodsUrlContext.Provider value={methodsUrl}>
            <div className="story-stack story-wide">
                <PageHeader
                    page={{
                        ...reports,
                        header: [
                            text('Financial results for the last quarter'),
                            methodButton(
                                'Export reports',
                                'export',
                                {},
                                { key: 'header.export' },
                            ),
                        ],
                        headerLayout: { alignment: 'between' },
                    }}
                />
            </div>
        </MethodsUrlContext.Provider>
    ),
}

/** `simple-header` heads simple pages such as sign-in, with a subheading schema. */
export const SimpleHeader: Story = {
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'simple-header',
                    { heading: 'Sign in', logo: 'Acme' },
                    { schema: [text('Use your work email to continue.')] },
                ),
                form(
                    [
                        textInput('email', 'Email address', { type: 'email' }),
                        textInput('password', 'Password', {
                            type: 'password',
                            revealable: true,
                        }),
                    ],
                    { email: '', password: '' },
                    { submitActionLabel: 'Sign in' },
                ),
            ]}
        />
    ),
}

/** `center` centers a child schema, up to its `maxWidth`. */
export const Center: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                component(
                    'center',
                    { maxWidth: 'md' },
                    {
                        schema: [
                            section(
                                {
                                    heading: 'Verify your email',
                                    description:
                                        'We sent a link to ada@example.com.',
                                },
                                [button('Resend email', { color: 'gray' })],
                            ),
                        ],
                    },
                ),
            ]}
        />
    ),
}

/** Each component in an `unordered-list` is one item. */
export const UnorderedList: Story = {
    render: () => (
        <SchemaStory
            schema={(['xs', 'sm', 'md', 'lg'] as const).map((size) =>
                component(
                    'unordered-list',
                    { size },
                    {
                        schema: [
                            text(`Bullet size ${size}`),
                            text('Unlimited projects'),
                            text('Priority support', {
                                badge: true,
                                color: 'success',
                            }),
                        ],
                    },
                ),
            )}
        />
    ),
}

/** A schema's layout puts its children in responsive columns. */
export const Grid: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        textInput('first', 'First name'),
                        textInput('last', 'Last name'),
                        textInput(
                            'email',
                            'Email address',
                            { type: 'email' },
                            { columnSpan: { default: 1, md: 'full' } },
                        ),
                        textInput('city', 'City'),
                        textInput('postcode', 'Postcode'),
                    ],
                    {
                        first: 'Ada',
                        last: 'Lovelace',
                        email: 'ada@example.com',
                        city: 'London',
                        postcode: 'EC1A',
                    },
                    { schemaLayout: { columns: { default: 1, md: 2 } } },
                ),
            ]}
        />
    ),
}
