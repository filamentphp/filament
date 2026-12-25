import type { KeyValueFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { form, keyValue, SchemaStory } from './support/schema'
import { rejectWith } from './support/server'

const rows = ['description', 'type', 'stock']
const values = {
    meta: rows,
    'meta.description.key': 'description',
    'meta.description.value': 'Filament is a collection of Laravel packages',
    'meta.type.key': 'og:type',
    'meta.type.value': 'website',
    'meta.stock.key': 'stock',
    'meta.stock.value': 0,
}

const meta = {
    title: 'Fields/Key-value',
    args: {
        keyLabel: 'Key',
        valueLabel: 'Value',
        addActionLabel: 'Add row',
        addable: true,
        reorderable: true,
        disabled: false,
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        keyValue('meta', 'Metadata', rows, {
                            props,
                            inputs: { disabled: props.disabled },
                        }),
                    ],
                    values,
                ),
            ]}
        />
    ),
} satisfies Meta<Partial<KeyValueFieldProps>>

export default meta
type Story = StoryObj<typeof meta>

/** Rows add, move and delete in the browser. */
export const Playground: Story = {}

/** A new form starts with one blank row, which isn't submitted. */
export const Blank: Story = {
    args: { reorderable: false },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form([keyValue('meta', 'Metadata', ['0'], { props })], {
                    meta: ['0'],
                    'meta.0.key': '',
                    'meta.0.value': null,
                }),
            ]}
        />
    ),
}

export const Disabled: Story = { args: { disabled: true } }

export const ReadOnly: Story = {
    args: { addable: false, reorderable: false },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        keyValue('meta', 'Metadata', rows, {
                            props,
                            inputs: { readOnly: true },
                            deletable: false,
                        }),
                    ],
                    values,
                ),
            ]}
        />
    ),
}

/** Saving marks both rows that share a key. */
export const DuplicateKeys: Story = {
    parameters: {
        server: rejectWith({
            'meta.description.key': 'The key field has a duplicate value.',
            'meta.type.key': 'The key field has a duplicate value.',
        }),
    },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                form([keyValue('meta', 'Metadata', rows, { props })], {
                    ...values,
                    'meta.type.key': 'description',
                }),
            ]}
        />
    ),
}
