import type { KeyValueEntryProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { textControls } from './support/layout'
import {
    component,
    keyValueEntry,
    keyValueEntryProps,
    methodButton,
    SchemaStory,
    section,
    slot,
    textEntry,
} from './support/schema'
import type { Server } from './support/server'

const meta = {
    title: 'Infolists/Key-value entry',
    args: keyValueEntryProps('Metadata', [
        {
            key: 'description',
            value: 'Filament is a collection of Laravel packages',
        },
        { key: 'og:type', value: 'website' },
        { key: 'og:site_name', value: 'Filament' },
    ]),
    argTypes: {
        ...textControls('placeholder', 'tooltip', 'emptyTooltip', 'url'),
        alignment: {
            control: 'inline-radio',
            options: ['start', 'center', 'end', 'justify'],
        },
    },
    render: (props) => (
        <SchemaStory schema={[component('key-value-entry', props)]} />
    ),
} satisfies Meta<KeyValueEntryProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Values: Story = {
    render: () => (
        <SchemaStory
            schema={[
                keyValueEntry('Product details', [
                    { key: 'stock', value: 0 },
                    { key: 'archived', value: false },
                    { key: 'notes', value: null },
                    { key: '<b>plain key</b>', value: '<i>plain value</i>' },
                    { key: 'identifier', value: '9007199254740993' },
                    { key: 'tags', value: '["sale","limited"]' },
                    { key: '10', value: 'ten' },
                    { key: '2', value: 'two' },
                ]),
            ]}
        />
    ),
}

export const LabelsAndLongValues: Story = {
    render: () => (
        <SchemaStory
            schema={[
                section({ heading: 'Product' }, [
                    keyValueEntry(
                        'Metadata',
                        [{ key: 'sku', value: 'ABC-123' }],
                        {
                            keyLabel: 'Property',
                            valueLabel: 'Setting',
                            inlineLabel: true,
                            hint: 'Read only',
                            helperText:
                                'These values are supplied by the product catalog.',
                        },
                    ),
                    textEntry('Status', 'Published'),
                    keyValueEntry(
                        'Additional metadata',
                        [
                            {
                                key: 'a-long-property-name-without-a-natural-break'.repeat(
                                    3,
                                ),
                                value: 'A long product description that wraps within its cell. '.repeat(
                                    6,
                                ),
                            },
                        ],
                        { hiddenLabel: true },
                    ),
                ]),
            ]}
        />
    ),
}

export const EmptyStates: Story = {
    render: () => (
        <SchemaStory
            schema={[
                keyValueEntry('Metadata', []),
                keyValueEntry('Optional settings', [], {
                    placeholder: 'No saved values',
                    emptyTooltip:
                        'Add settings to the product to display them here.',
                }),
                keyValueEntry('No placeholder', [], { placeholder: null }),
            ]}
        />
    ),
}

const server: Server = ({ component, method }) =>
    component === 'metadata.@action.inspectMetadata' && method === 'action'
        ? { result: null }
        : {
              result: null,
              outcome: 'failure',
              message: 'Unknown metadata action.',
          }

export const LinksAndActions: Story = {
    parameters: { server },
    render: () => (
        <SchemaStory
            schema={[
                keyValueEntry('Settings', [{ key: 'theme', value: 'dark' }], {
                    url: '#metadata',
                    tooltip: 'View product metadata',
                }),
                keyValueEntry(
                    'Metadata',
                    [{ key: 'sku', value: 'ABC-123' }],
                    {
                        tooltip: 'Inspect product metadata',
                        extraEntryWrapperAttributes: { id: 'metadata' },
                    },
                    {
                        key: 'metadata',
                        schema: [
                            slot('action', [
                                methodButton(
                                    'Inspect metadata',
                                    'inspectMetadata',
                                    {
                                        successNotificationTitle:
                                            'Metadata inspected',
                                    },
                                    { key: 'metadata.@action.inspectMetadata' },
                                ),
                            ]),
                        ],
                    },
                ),
                keyValueEntry('Missing metadata', [], {
                    placeholder: 'View product settings',
                    url: '#metadata',
                    emptyTooltip: 'No metadata has been saved.',
                }),
            ]}
        />
    ),
}
