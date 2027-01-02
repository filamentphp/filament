import { TenantMenu, TranslationProvider } from '@filament-hq/ui/react'
import type {
    NavigationGroup,
    SubNavigationPosition,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { MethodsUrlContext } from '../node_modules/@filament-hq/ui/react/call-method'
import {
    BrandingContext,
    Logo,
} from '../node_modules/@filament-hq/ui/react/logo'
import { PageHeader } from '../node_modules/@filament-hq/ui/react/page-header'
import { PageContent } from '../node_modules/@filament-hq/ui/react/pages/page'
import { SidebarNavigation } from '../node_modules/@filament-hq/ui/react/sidebar'
import { UserMenu } from '../node_modules/@filament-hq/ui/react/user-menu'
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

const userMenu = {
    name: 'Amira Haddad',
    before: [
        button(
            'Profile',
            { icon: 'heroicon-user-circle', url: '#profile' },
            { key: 'profile' },
        ),
    ],
    themeSwitcher: { defaultThemeMode: 'system' as const },
    groups: [
        [
            button(
                'Billing',
                { icon: 'heroicon-banknotes', url: '#billing' },
                { key: 'billing' },
            ),
        ],
        [
            button(
                'Sign out',
                {
                    icon: 'heroicon-arrow-left-end-on-rectangle',
                    url: '#logout',
                    postToUrl: true,
                },
                { key: 'logout' },
            ),
        ],
    ],
}

export const UserMenuPositions: Story = {
    render: () => (
        <div className="story-stack story-wide">
            <div className="fi-topbar">
                <div className="fi-topbar-start">
                    <span className="fi-logo">Admin</span>
                </div>
                <div className="fi-topbar-end">
                    <UserMenu {...userMenu} />
                </div>
            </div>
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
                        <div className="fi-sidebar-footer">
                            <UserMenu
                                {...userMenu}
                                sidebar
                                collapsed={collapsed}
                            />
                        </div>
                    </aside>
                ))}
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

// The server sends a `type` the browser hasn't registered, such as after a deploy.
export const UnavailableComponent: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        section({ heading: 'Project' }, [
                            textInput('name', 'Name'),
                            { type: 'rating-v2', key: 'form.rating', props: {} },
                            textInput('code', 'Code'),
                        ]),
                    ],
                    { name: 'Atlas', code: 'ATL' },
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
                        methodsUrl,
                        title: 'Orders',
                        heading: 'Orders',
                        breadcrumbs: [
                            { label: 'Orders', url: '#orders' },
                            { label: 'List' },
                        ],
                        headerActions: [
                            button(
                                'Create order',
                                { url: '#create' },
                                {
                                    key: 'headerActions.create',
                                },
                            ),
                        ],
                        schema: [],
                    }}
                />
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

const payment = [textInput('name', 'Cardholder name')]
const address = [textInput('street', 'Street address')]

export const PageAreas: Story = {
    parameters: {
        server: (({ method, component, state }) => {
            if (method !== 'submit') return { result: null }
            if (component === 'address' && !state.street) {
                return {
                    result: null,
                    errors: { street: 'Enter a street address.' },
                }
            }

            return {
                result: null,
                submitted: {
                    state,
                    schema: component === 'address' ? address : payment,
                },
            }
        }) satisfies Server,
    },
    render: (_, { globals }) => (
        <TranslationProvider
            locale="en"
            direction={globals.direction}
            translations={{}}
        >
            <MethodsUrlContext.Provider value={methodsUrl}>
                <div className="fi-page story-wide">
                    <PageContent
                        page={{
                            methodsUrl,
                            title: 'Order #1042',
                            heading: 'Order #1042',
                            breadcrumbs: [
                                { label: 'Orders', url: '#orders' },
                                { label: 'Order #1042' },
                            ],
                            headingSchema: [
                                text('Order #1042'),
                                text('Draft', {
                                    badge: true,
                                    color: 'warning',
                                }),
                            ],
                            headingLayout: {
                                alignment: 'start',
                                gap: 'compact',
                            },
                            subheadingSchema: [
                                text(
                                    'Changes to payment and delivery are saved separately.',
                                ),
                            ],
                            headerActions: [
                                button(
                                    'Save address',
                                    { submit: 'address' },
                                    { key: 'headerActions.save' },
                                ),
                            ],
                            headerActionsLayout: { alignment: 'end' },
                            schema: [
                                section({ heading: 'Payment' }, [
                                    form(
                                        payment,
                                        { name: '' },
                                        {
                                            key: 'payment',
                                            submitActionLabel: 'Save payment',
                                        },
                                    ),
                                ]),
                                section({ heading: 'Delivery' }, [
                                    form(
                                        address,
                                        { street: '' },
                                        {
                                            key: 'address',
                                            submitActionLabel: 'Save address',
                                        },
                                    ),
                                ]),
                            ],
                            schemaLayout: { columns: { lg: 2 } },
                            footer: [text('Last edited by Alex Morgan')],
                            footerLayout: { alignment: 'end' },
                        }}
                    />
                </div>
            </MethodsUrlContext.Provider>
        </TranslationProvider>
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

const logo = (color: string) =>
    `data:image/svg+xml,${encodeURIComponent(
        `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 24"><rect width="24" height="24" rx="6" fill="#4f46e5"/><text x="32" y="17.5" font-family="system-ui, sans-serif" font-size="16" font-weight="650" fill="${color}">Acme</text></svg>`,
    )}`

/** `simple-header` heads simple pages such as sign-in, with a subheading schema. */
export const SimpleHeader: Story = {
    render: () => (
        <BrandingContext.Provider
            value={{
                brandName: 'Acme',
                brandLogo: logo('#111827'),
                darkModeBrandLogo: logo('#f9fafb'),
            }}
        >
            <SchemaStory
                schema={[
                    component(
                        'simple-header',
                        { heading: 'Sign in', logo: true },
                        { schema: [text('Use your work email to continue.')] },
                    ),
                    form(
                        [
                            textInput('email', 'Email address', {
                                type: 'email',
                            }),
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
        </BrandingContext.Provider>
    ),
}

/**
 * The panel's logo in the topbar: the brand name without a logo, one logo for
 * both appearances, a logo for each appearance, and the brand name when the
 * image fails to load.
 */
export const Branding: Story = {
    render: () => (
        <div className="story-stack">
            {[
                { brandName: 'Acme' },
                { brandName: 'Acme', brandLogo: logo('#4f46e5') },
                {
                    brandName: 'Acme',
                    brandLogo: logo('#111827'),
                    darkModeBrandLogo: logo('#f9fafb'),
                },
                { brandName: 'Acme', brandLogo: '/missing-logo.svg' },
            ].map((panel, index) => (
                <div key={index} className="fi-topbar">
                    <div className="fi-topbar-start">
                        <a href="#home" className="fi-logo">
                            <Logo panel={panel} />
                        </a>
                    </div>
                </div>
            ))}
        </div>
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

const customerPages: NavigationGroup[] = [
    {
        items: [
            {
                label: 'View',
                icon: 'panels::resources.pages.view-record.navigation-item',
                url: '#view',
                active: false,
            },
            {
                label: 'Edit',
                icon: 'panels::resources.pages.edit-record.navigation-item',
                url: '#edit',
                active: true,
            },
            {
                label: 'Contact',
                icon: 'heroicon-o-phone',
                url: '#contact',
                active: false,
            },
            {
                label: 'Addresses',
                icon: 'panels::resources.pages.manage-related-records.navigation-item',
                url: '#addresses',
                active: false,
                badge: '3',
            },
        ],
    },
    {
        label: 'Billing',
        items: [
            { label: 'Payments', url: '#payments', active: false },
            { label: 'Invoices', url: '#invoices', active: false, badge: '0' },
        ],
    },
]

function subNavigationStory(position: SubNavigationPosition): Story {
    return {
        render: (_, { globals }) => (
            <TranslationProvider
                locale="en"
                direction={globals.direction}
                translations={{}}
            >
                <MethodsUrlContext.Provider value={methodsUrl}>
                    <div
                        className={`fi-page fi-page-has-sub-navigation fi-page-has-sub-navigation-${position} story-wide`}
                    >
                        <PageContent
                            page={{
                                methodsUrl,
                                title: 'Edit Acme Ltd',
                                heading: 'Edit Acme Ltd',
                                breadcrumbs: [
                                    { label: 'Customers', url: '#customers' },
                                    { label: 'Acme Ltd' },
                                    { label: 'Edit' },
                                ],
                                subNavigation: customerPages,
                                subNavigationPosition: position,
                                schema: [
                                    section({ heading: 'Details' }, [
                                        text('Acme Ltd, customer since 2021.'),
                                    ]),
                                ],
                            }}
                        />
                    </div>
                </MethodsUrlContext.Provider>
            </TranslationProvider>
        ),
    }
}

export const SubNavigationStart = subNavigationStory('start')

export const SubNavigationEnd = subNavigationStory('end')

export const SubNavigationTop = subNavigationStory('top')
