import type { RepeaterFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    checkbox,
    form,
    options,
    repeater,
    SchemaStory,
    select,
    textInput,
} from './support/schema'
import { rejectWith } from './support/server'

const tasks = {
    tasks: ['design', 'build', 'launch'],
    'tasks.design.title': 'Design the onboarding flow',
    'tasks.design.owner': 'ada',
    'tasks.design.done': true,
    'tasks.build.title': 'Build the invite API',
    'tasks.build.owner': 'grace',
    'tasks.build.done': false,
    'tasks.launch.title': 'Write the launch post',
    'tasks.launch.owner': null,
    'tasks.launch.done': false,
}

const owners = options({
    ada: 'Ada Lovelace',
    grace: 'Grace Hopper',
    linus: 'Linus Torvalds',
})

const taskFields = (path: string) => [
    textInput(`${path}.title`, 'Title', { required: true }),
    select(`${path}.owner`, 'Owner', {
        options: owners,
        placeholder: 'Unassigned',
    }),
    checkbox(`${path}.done`, 'Done'),
]

const taskRepeater = (props: Partial<RepeaterFieldProps> = {}) =>
    repeater('tasks', 'Tasks', tasks.tasks, taskFields, {
        props: { addActionLabel: 'Add task', ...props },
        defaults: { title: '', owner: null, done: false },
        itemLabel: (item) =>
            String(tasks[`tasks.${item}.title` as keyof typeof tasks]),
    })

const meta = {
    title: 'Fields/Repeater',
    args: {
        collapsible: false,
        cloneable: true,
        reorderableWithDragAndDrop: true,
        reorderableWithButtons: false,
        addBetween: false,
        itemNumbers: false,
        itemHeaders: true,
        addActionAlignment: 'center',
        maxItems: null,
        disabled: false,
    },
    argTypes: {
        addActionAlignment: {
            control: 'inline-radio',
            options: ['start', 'center', 'end'],
        },
    },
    render: (props) => (
        <SchemaStory wide schema={[form([taskRepeater(props)], tasks)]} />
    ),
} satisfies Meta<Partial<RepeaterFieldProps>>

export default meta
type Story = StoryObj<typeof meta>

/** Rows add, clone, move and delete in the browser. Change the repeater's settings in Controls. */
export const Playground: Story = {}

export const Collapsible: Story = {
    args: { collapsible: true, itemNumbers: true },
}

export const ReorderWithButtons: Story = {
    args: {
        reorderableWithDragAndDrop: false,
        reorderableWithButtons: true,
        addBetween: true,
    },
}

/** `simple` repeats one field per row, without item headers. */
export const Simple: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        repeater(
                            'emails',
                            'Notification emails',
                            ['a', 'b'],
                            (path) => [
                                textInput(`${path}.email`, 'Email address', {
                                    type: 'email',
                                    prefixIcon: 'heroicon-envelope',
                                    inlinePrefix: true,
                                }),
                            ],
                            {
                                props: {
                                    simple: true,
                                    addActionLabel: 'Add email',
                                    addActionAlignment: 'start',
                                },
                                defaults: { email: '' },
                            },
                        ),
                    ],
                    {
                        emails: ['a', 'b'],
                        'emails.a.email': 'billing@example.com',
                        'emails.b.email': 'finance@example.com',
                    },
                ),
            ]}
        />
    ),
}

/** `table` lays rows out under one heading per field. Saving rejects a quantity twice and a price, to show cells' errors. */
export const Table: Story = {
    parameters: {
        server: rejectWith({
            'lines.two.quantity': [
                'Order at most 10.',
                'Order in multiples of 5.',
            ],
            'lines.three.price': 'Hosting is billed at $59 a month.',
        }),
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        repeater(
                            'lines',
                            'Invoice lines',
                            ['one', 'two', 'three'],
                            (path) => [
                                textInput(
                                    `${path}.description`,
                                    'Description',
                                    { hiddenLabel: true },
                                ),
                                textInput(`${path}.quantity`, 'Quantity', {
                                    type: 'integer',
                                    hiddenLabel: true,
                                    minValue: 1,
                                }),
                                textInput(`${path}.price`, 'Unit price', {
                                    type: 'numeric',
                                    hiddenLabel: true,
                                    prefix: '$',
                                    inlinePrefix: true,
                                }),
                            ],
                            {
                                props: {
                                    addActionLabel: 'Add line',
                                    addActionAlignment: 'start',
                                    reorderableWithDragAndDrop: true,
                                    table: [
                                        {
                                            label: 'Description',
                                            required: true,
                                            hiddenHeaderLabel: false,
                                            wrapHeader: false,
                                            alignment: 'start',
                                            verticalAlignment: 'center',
                                            width: null,
                                        },
                                        {
                                            label: 'Quantity',
                                            hiddenHeaderLabel: false,
                                            wrapHeader: false,
                                            alignment: 'start',
                                            verticalAlignment: 'center',
                                            width: '8rem',
                                        },
                                        {
                                            label: 'Unit price',
                                            hiddenHeaderLabel: false,
                                            wrapHeader: false,
                                            alignment: 'start',
                                            verticalAlignment: 'center',
                                            width: '10rem',
                                        },
                                    ],
                                },
                                defaults: {
                                    description: '',
                                    quantity: 1,
                                    price: null,
                                },
                            },
                        ),
                    ],
                    {
                        lines: ['one', 'two', 'three'],
                        'lines.one.description': 'Design retainer (December)',
                        'lines.one.quantity': 1,
                        'lines.one.price': 4800,
                        'lines.two.description': 'Illustration set',
                        'lines.two.quantity': 12,
                        'lines.two.price': 150,
                        'lines.three.description': 'Hosting',
                        'lines.three.quantity': 1,
                        'lines.three.price': 49,
                    },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}

/** `grid` places rows in columns. */
export const Grid: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        repeater(
                            'contacts',
                            'Contacts',
                            ['ada', 'grace'],
                            (path) => [
                                textInput(`${path}.name`, 'Name'),
                                textInput(`${path}.email`, 'Email', {
                                    type: 'email',
                                }),
                            ],
                            {
                                props: {
                                    grid: { md: 2 },
                                    addActionLabel: 'Add contact',
                                    cloneable: true,
                                },
                                defaults: { name: '', email: '' },
                                itemLabel: (item) =>
                                    item === 'ada'
                                        ? 'Ada Lovelace'
                                        : 'Grace Hopper',
                            },
                        ),
                    ],
                    {
                        contacts: ['ada', 'grace'],
                        'contacts.ada.name': 'Ada Lovelace',
                        'contacts.ada.email': 'ada@example.com',
                        'contacts.grace.name': 'Grace Hopper',
                        'contacts.grace.email': 'grace@example.com',
                    },
                ),
            ]}
        />
    ),
}

export const Empty: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        repeater('tasks', 'Tasks', [], taskFields, {
                            props: { addActionLabel: 'Add task' },
                            defaults: { title: '', owner: null, done: false },
                        }),
                    ],
                    { tasks: [] },
                ),
            ]}
        />
    ),
}
