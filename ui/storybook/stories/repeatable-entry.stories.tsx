import type {
    RepeatableEntryProps,
    SchemaComponent,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, entryItem, SchemaStory, textEntry } from './support/schema'

const people = [
    ['Ada Lovelace', 'Owner', 'success'],
    ['Grace Hopper', 'Admin', 'info'],
    ['Linus Torvalds', 'Member', 'gray'],
] as const

const rows = (): SchemaComponent[] =>
    people.map(([name, role, color]) =>
        component(
            'repeatable-item',
            {},
            {
                schema: [
                    textEntry('Name', name, { weight: 'medium' }),
                    textEntry('Role', null, {
                        badge: true,
                        items: [entryItem(role, { color })],
                    }),
                ],
            },
        ),
    )

const column = (label: string) => ({
    label,
    hiddenHeaderLabel: false,
    wrapHeader: false,
    alignment: 'start' as const,
    verticalAlignment: 'center' as const,
    width: null,
})

const meta = {
    title: 'Infolists/Repeatable entry',
    args: {
        label: 'Members',
        placeholder: 'No members',
        hiddenLabel: false,
        inlineLabel: false,
        contained: true,
        table: null,
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[component('repeatable-entry', props, { schema: rows() })]}
        />
    ),
} satisfies Meta<RepeatableEntryProps>

export default meta
type Story = StoryObj<typeof meta>

/** One read-only item per record. Turn off `contained` in Controls. */
export const Playground: Story = {}

/** `table` lays the items out under column headings. */
export const Table: Story = {
    args: { table: [column('Name'), column('Role')] },
}

export const Empty: Story = {
    render: (props) => (
        <SchemaStory
            schema={[component('repeatable-entry', props, { schema: [] })]}
        />
    ),
}
