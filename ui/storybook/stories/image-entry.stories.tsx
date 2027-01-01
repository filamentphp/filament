import type { ImageEntryItem, ImageEntryProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import office from './support/office.svg?no-inline'
import { component, imageEntryProps, SchemaStory } from './support/schema'

function avatar(name: string, hue: number): ImageEntryItem {
    const initials = name
        .split(' ')
        .map((part) => part[0])
        .join('')
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 80 80"><rect width="80" height="80" fill="oklch(0.62 0.13 ${hue})"/><text x="40" y="50" font-family="sans-serif" font-size="28" font-weight="600" fill="white" text-anchor="middle">${initials}</text></svg>`

    return {
        src: `data:image/svg+xml,${encodeURIComponent(svg)}`,
        alt: name,
        tooltip: name,
        url: null,
    }
}

const colleagues = [
    avatar('Ada Brooks', 25),
    avatar('Lin Chen', 160),
    avatar('Sam Rivera', 260),
    avatar('Noor Haddad', 320),
]

const photo: ImageEntryItem = {
    src: office,
    alt: 'Our London office',
    tooltip: null,
    url: null,
}

const meta = {
    title: 'Infolists/Image entry',
    args: imageEntryProps('Office', [photo]),
    render: (props) => (
        <SchemaStory schema={[component('image-entry', props)]} />
    ),
} satisfies Meta<ImageEntryProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Shapes: Story = {
    render: () => (
        <SchemaStory
            schema={[
                component('image-entry', imageEntryProps('Office', [photo])),
                component(
                    'image-entry',
                    imageEntryProps('Square', [photo], {
                        square: true,
                        imageHeight: 64,
                    }),
                ),
                component(
                    'image-entry',
                    imageEntryProps('Author', [colleagues[0]], {
                        circular: true,
                        imageHeight: 40,
                    }),
                ),
                component(
                    'image-entry',
                    imageEntryProps('Editors', colleagues.slice(0, 2), {
                        circular: true,
                        imageHeight: 64,
                        limitedRemainingCount: 2,
                    }),
                ),
                component(
                    'image-entry',
                    imageEntryProps('Header image', [], {
                        placeholder: 'No image yet',
                    }),
                ),
            ]}
        />
    ),
}

export const Stacked: Story = {
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'image-entry',
                    imageEntryProps('Colleagues', colleagues, {
                        circular: true,
                        stacked: true,
                    }),
                ),
                component(
                    'image-entry',
                    imageEntryProps('Reviewers', colleagues.slice(0, 3), {
                        circular: true,
                        stacked: true,
                        limitedRemainingCount: 12,
                        limitedRemainingTextTooltip: 'Twelve more reviewers',
                    }),
                ),
                component(
                    'image-entry',
                    imageEntryProps('Gallery', [photo, photo, photo], {
                        square: true,
                        imageHeight: 64,
                        limitedRemainingCount: 2,
                    }),
                ),
            ]}
        />
    ),
}
