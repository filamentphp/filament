import type { ColorPickerFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    colorPicker,
    colorPickerProps,
    component,
    form,
    SchemaStory,
} from './support/schema'
import { rejectWith } from './support/server'

const brandColors = [
    { color: '#ef4444', label: 'Red' },
    { color: '#f59e0b', label: 'Amber' },
    { color: '#22c55e', label: 'Green' },
    { color: '#3b82f6', label: 'Blue' },
    { color: '#111827', label: '#111827' },
]

const meta = {
    title: 'Fields/Color Picker',
    args: colorPickerProps('color', 'Brand color', {
        presetColors: brandColors,
        eyeDropper: true,
        copyable: true,
        helperText: 'Pick a color, or type one such as #0ea5e9.',
    }),
    argTypes: {
        format: {
            control: 'inline-radio',
            options: ['hex', 'hsl', 'rgb', 'rgba'],
        },
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form([component('color-picker', props)], { color: '#3b82f6' }),
            ]}
        />
    ),
} satisfies Meta<ColorPickerFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** Click the input or the swatch, or press the down arrow, to open the panel. Change `format` in Controls. */
export const Playground: Story = {}

/** Each format writes the picked color in its own syntax. Only RGBA has an opacity slider. */
export const Formats: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        colorPicker('hex', 'HEX'),
                        colorPicker('hsl', 'HSL', { format: 'hsl' }),
                        colorPicker('rgb', 'RGB', { format: 'rgb' }),
                        colorPicker('rgba', 'RGBA', { format: 'rgba' }),
                    ],
                    {
                        hex: '#0ea5e9',
                        hsl: 'hsl(199, 89%, 48%)',
                        rgb: 'rgb(14, 165, 233)',
                        rgba: 'rgba(14, 165, 233, 0.5)',
                    },
                ),
            ]}
        />
    ),
}

/** An empty field shows an empty swatch, and text that isn't a color shows a struck-out one. */
export const States: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        colorPicker('empty', 'Empty', {
                            placeholder: '#0ea5e9',
                        }),
                        colorPicker('invalid', 'Badly formed'),
                        colorPicker('read_only', 'Read-only', {
                            readOnly: true,
                            copyable: true,
                        }),
                        colorPicker('disabled', 'Disabled', {
                            disabled: true,
                        }),
                    ],
                    {
                        empty: null,
                        invalid: 'not a color',
                        read_only: '#22c55e',
                        disabled: '#111827',
                    },
                ),
            ]}
        />
    ),
}

/** The server's error stays beside the field, with the text as typed. */
export const Validation: Story = {
    parameters: {
        server: rejectWith({
            color: 'The brand color field format is invalid.',
        }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [colorPicker('color', 'Brand color', { required: true })],
                    { color: 'blue-ish' },
                ),
            ]}
        />
    ),
}

/** A developer's loading placeholder shows, with a loading status, until the picker loads. */
export const LoadingPlaceholder: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        colorPicker('color', 'Brand color', {
                            loadingPlaceholder:
                                '<span class="loading-text">Loading colors…</span>',
                        }),
                    ],
                    { color: '#3b82f6' },
                ),
            ]}
        />
    ),
}
