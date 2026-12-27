import type { ImageProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { textControls } from './support/layout'
import office from './support/office.svg?no-inline'
import {
    checkbox,
    component,
    form,
    image,
    imageProps,
    methodButton,
    SchemaStory,
    section,
    select,
    options,
    text,
} from './support/schema'
import type { Server } from './support/server'

const alignments = ['start', 'center', 'end', 'left', 'right'] as const

const meta = {
    title: 'Foundations/Image',
    args: imageProps(office, 'Our London office'),
    argTypes: {
        ...textControls('url', 'alt', 'tooltip'),
        alignment: { control: 'inline-radio', options: alignments },
        circular: { control: 'boolean' },
    },
    render: (props) => <SchemaStory schema={[component('image', props)]} />,
} satisfies Meta<ImageProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const SizingAndCropping: Story = {
    render: () => (
        <SchemaStory
            schema={[
                section({ heading: 'Default height' }, [
                    image(office, 'Office at the default 8rem height'),
                ]),
                section({ heading: 'Proportional width' }, [
                    image(office, 'Office at 320 pixels wide', {
                        imageWidth: 320,
                        imageHeight: 'auto',
                    }),
                ]),
                section({ heading: 'Circular crop' }, [
                    image(office, 'Office cropped to a circle', {
                        imageWidth: 96,
                        imageHeight: 96,
                        circular: true,
                    }),
                ]),
            ]}
        />
    ),
}

/** Every alignment follows the Direction toolbar: left aligns like start, right like end. */
export const Alignment: Story = {
    render: () => (
        <SchemaStory
            schema={alignments.map((alignment) =>
                section({ heading: alignment }, [
                    image(office, `Office aligned ${alignment}`, {
                        imageHeight: 64,
                        alignment,
                    }),
                ]),
            )}
        />
    ),
}

/** Focus or hover the informative image. Decorative and duplicate text add no tooltip or tab stop. */
export const AccessibleDescriptions: Story = {
    render: () => (
        <SchemaStory
            schema={[
                section({ heading: 'Informative image' }, [
                    image(office, 'Our London office', {
                        tooltip: 'Open Monday to Friday',
                        extraAttributes: {
                            'aria-describedby': 'office-photo-description',
                        },
                    }),
                    text('Photographed in 2024', {
                        extraAttributes: { id: 'office-photo-description' },
                    }),
                ]),
                section({ heading: 'Decorative image' }, [
                    image(office, '', { tooltip: 'Not announced' }),
                ]),
                section({ heading: 'Matching alternative text and tooltip' }, [
                    image(office, 'Office exterior', {
                        tooltip: 'Office exterior',
                    }),
                ]),
            ]}
        />
    ),
}

/** Form state changes the image in the browser, without calling a backend. */
export const Expressions: Story = {
    parameters: {
        server: (({ component, method }) =>
            component === 'preview.reset' && method === 'action'
                ? {
                      result: null,
                      state: {
                          circular: false,
                          alignment: 'start',
                          decorative: false,
                      },
                  }
                : { result: null }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkbox('circular', 'Circular crop'),
                        checkbox('decorative', 'Decorative image'),
                        select('alignment', 'Alignment', {
                            options: options(
                                Object.fromEntries(
                                    alignments.map((alignment) => [
                                        alignment,
                                        alignment,
                                    ]),
                                ),
                            ),
                        }),
                        image(
                            office,
                            'Our London office',
                            { tooltip: 'Open Monday to Friday' },
                            {
                                key: 'preview.image',
                                expressions: {
                                    circular: { state: 'circular' },
                                    alignment: { state: 'alignment' },
                                    alt: {
                                        if: [
                                            { state: 'decorative' },
                                            { value: '' },
                                            { value: 'Our London office' },
                                        ],
                                    },
                                    imageWidth: {
                                        if: [
                                            { state: 'circular' },
                                            { value: 96 },
                                            { value: 320 },
                                        ],
                                    },
                                    imageHeight: {
                                        if: [
                                            { state: 'circular' },
                                            { value: 96 },
                                            { value: 'auto' },
                                        ],
                                    },
                                },
                            },
                        ),
                        methodButton(
                            'Reset preview',
                            'reset',
                            {
                                action: { method: 'action', writing: true },
                            },
                            { key: 'preview.reset' },
                        ),
                    ],
                    { circular: false, decorative: false, alignment: 'start' },
                    { key: 'preview', submitActionLabel: null },
                ),
            ]}
        />
    ),
}
