import type { TextareaFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { textControls } from './support/layout'
import { component, form, SchemaStory } from './support/schema'

const meta = {
    title: 'Fields/Textarea',
    args: {
        name: 'description',
        label: 'Description',
        placeholder: 'Describe the project…',
        helperText: 'Visible to everyone on the project.',
        required: false,
        disabled: false,
        live: null,
        rows: null,
        cols: null,
        autosize: false,
        grammarlyDisabled: false,
        readOnly: false,
        minLength: null,
        maxLength: null,
        autocomplete: null,
    },
    argTypes: {
        ...textControls('placeholder', 'helperText', 'autocomplete'),
        rows: { control: 'number' },
        cols: { control: 'number' },
        minLength: { control: 'number' },
        maxLength: { control: 'number' },
    },
    render: (props) => (
        <SchemaStory
            schema={[form([component('textarea', props)], { description: '' })]}
        />
    ),
} satisfies Meta<TextareaFieldProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Autosizing: Story = {
    args: { autosize: true, rows: 3 },
    render: (props) => (
        <SchemaStory
            schema={[
                form([component('textarea', props)], {
                    description:
                        'Launch the new storefront.\n\nCheck the mobile layout.\nReview translations.\nPublish the catalog.',
                }),
            ]}
        />
    ),
}
