import type { FieldsetProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    component,
    fieldset,
    form,
    SchemaStory,
    textInput,
} from './support/schema'

const addressFields = () => [
    textInput('street', 'Street address'),
    textInput('city', 'City'),
    textInput('postcode', 'Postcode'),
]

const address = {
    street: '12 Analytical Row',
    city: 'London',
    postcode: 'EC1A 1BB',
}

const meta = {
    title: 'Layout/Fieldset',
    args: {
        label: 'Shipping address',
        contained: true,
        hiddenLabel: false,
        markedAsRequired: false,
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form(
                    [
                        component('fieldset', props, {
                            schema: addressFields(),
                            schemaLayout: { columns: { md: 2 } },
                        }),
                    ],
                    address,
                ),
            ]}
        />
    ),
} satisfies Meta<FieldsetProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Variants: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        fieldset('Contained', addressFields()),
                        fieldset('Uncontained', addressFields(), {
                            contained: false,
                        }),
                        fieldset('Required group', addressFields(), {
                            markedAsRequired: true,
                        }),
                    ],
                    address,
                ),
            ]}
        />
    ),
}
