import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    component,
    SchemaStory,
    section,
    text,
    textInput,
    form,
} from './support/schema'

const meta = {
    title: 'Layout/Other',
    render: () => <div />,
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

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
