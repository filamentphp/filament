import type { FlexProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    checkbox,
    component,
    form,
    methodButton,
    repeater,
    SchemaStory,
    section,
    text,
    textInput,
} from './support/schema'
import { rejectWith } from './support/server'

const defaults = {
    from: 'default',
    alignment: 'start',
    verticalAlignment: 'start',
} satisfies FlexProps

const meta = {
    title: 'Layout/Flex',
    args: defaults,
    argTypes: {
        from: {
            control: 'select',
            options: ['default', 'sm', 'md', 'lg', 'xl', '2xl'],
        },
        alignment: {
            control: 'select',
            options: [
                'start',
                'center',
                'end',
                'between',
                'left',
                'right',
                'justify',
            ],
        },
        verticalAlignment: {
            control: 'inline-radio',
            options: ['start', 'center', 'end'],
        },
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        component('flex', props, {
                            schema: [
                                textInput('first_name', 'First name'),
                                textInput('last_name', 'Last name'),
                            ],
                        }),
                    ],
                    { first_name: 'Ada', last_name: 'Lovelace' },
                ),
            ]}
        />
    ),
} satisfies Meta<FlexProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

/** Intrinsic-width children leave room for horizontal and vertical alignment. */
export const Alignment: Story = {
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                component('flex', props, {
                    schema: [
                        component(
                            'text',
                            {
                                content: 'Draft',
                                badge: true,
                                color: 'gray',
                                size: null,
                                weight: null,
                            },
                            { grow: false },
                        ),
                        methodButton(
                            'Preview',
                            'preview',
                            { color: 'gray' },
                            { grow: false },
                        ),
                        methodButton('Publish', 'publish', {}, { grow: false }),
                    ],
                }),
            ]}
        />
    ),
}

/** Both fields use the full width below `md`; only the first grows in a row. */
export const Responsive: Story = {
    parameters: {
        server: rejectWith({ email: 'Enter a valid email address.' }),
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        component(
                            'flex',
                            { ...props, from: 'md' },
                            {
                                schema: [
                                    textInput('name', 'Full name', {
                                        required: true,
                                    }),
                                    textInput(
                                        'email',
                                        'Email address',
                                        {
                                            type: 'email',
                                            required: true,
                                        },
                                        { grow: false },
                                    ),
                                ],
                            },
                        ),
                    ],
                    { name: 'Ada Lovelace', email: 'ada@example.com' },
                ),
            ]}
        />
    ),
}

/** Growth and visibility follow form state without replacing the fields. */
export const DynamicGrowth: Story = {
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        checkbox('grow', 'Grow location'),
                        checkbox('hide', 'Hide location'),
                        component(
                            'flex',
                            { ...props, from: 'md' },
                            {
                                schema: [
                                    textInput('name', 'Name'),
                                    textInput(
                                        'city',
                                        'Location',
                                        {},
                                        {
                                            grow: false,
                                            growWhen: { state: 'grow' },
                                            hiddenWhen: { state: 'hide' },
                                        },
                                    ),
                                ],
                            },
                        ),
                    ],
                    {
                        name: 'Ada Lovelace',
                        city: 'London',
                        grow: false,
                        hide: false,
                    },
                ),
            ]}
        />
    ),
}

/** An inner Flex keeps its breakpoint and spacing independent of its parent. */
export const Nested: Story = {
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                component(
                    'flex',
                    { ...props, from: 'md' },
                    {
                        schema: [
                            section({ heading: 'Publication' }, [
                                text('The Analytical Engine', {
                                    color: 'gray',
                                }),
                                text(
                                    'A long publication title remains inside its growing column.',
                                ),
                            ]),
                            component(
                                'flex',
                                {
                                    ...props,
                                    from: 'lg',
                                    verticalAlignment: 'center',
                                },
                                {
                                    grow: false,
                                    schemaLayout: { gap: 'compact' },
                                    schema: [
                                        text('Draft', { badge: true }),
                                        methodButton(
                                            'Preview',
                                            'preview',
                                            { color: 'gray' },
                                            { grow: false },
                                        ),
                                    ],
                                },
                            ),
                        ],
                    },
                ),
            ]}
        />
    ),
}

/** New and cloned rows each read their own growth expression. */
export const RepeatedItems: Story = {
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        repeater(
                            'contacts',
                            'Contacts',
                            ['ada'],
                            (path) => [
                                checkbox(`${path}.grow`, 'Grow location'),
                                component(
                                    'flex',
                                    { ...props, from: 'md' },
                                    {
                                        schema: [
                                            textInput(`${path}.name`, 'Name'),
                                            textInput(
                                                `${path}.city`,
                                                'Location',
                                                {},
                                                {
                                                    grow: false,
                                                    growWhen: {
                                                        state: `${path}.grow`,
                                                    },
                                                },
                                            ),
                                        ],
                                    },
                                ),
                            ],
                            {
                                props: {
                                    addActionLabel: 'Add contact',
                                    cloneable: true,
                                },
                                defaults: { name: '', city: '', grow: false },
                            },
                        ),
                    ],
                    {
                        contacts: ['ada'],
                        'contacts.ada.name': 'Ada Lovelace',
                        'contacts.ada.city': 'London',
                        'contacts.ada.grow': false,
                    },
                ),
            ]}
        />
    ),
}
