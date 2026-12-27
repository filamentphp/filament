import type {
    Expression,
    IconSize,
    SchemaIconProps,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import {
    checkbox,
    component,
    form,
    inline,
    row,
    SchemaStory,
    schemaIcon,
    text,
} from './support/schema'

const sizes: IconSize[] = ['xs', 'sm', 'md', 'lg', 'xl', '2xl']

const meta = {
    title: 'Foundations/Schema icon',
    args: {
        icon: 'heroicon-check-circle',
        color: 'primary',
        size: null,
        tooltip: null,
    },
    argTypes: {
        ...textControls('icon', 'tooltip'),
        color: { control: 'select', options: colors },
        size: { control: 'inline-radio', options: [null, ...sizes] },
    },
    render: (props) => <SchemaStory schema={[component('icon', props)]} />,
} satisfies Meta<SchemaIconProps>

export default meta
type Story = StoryObj<typeof meta>

/** The schema `icon` component. Without a label or tooltip, it's decorative. */
export const Playground: Story = {}

/** `md` is the default. */
export const Sizes: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={sizes.map((size) => schemaIcon('heroicon-star', { size }))}
        />
    ),
}

export const Colors: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={colors.map((color) =>
                schemaIcon('heroicon-check-circle', { color, size: 'lg' }),
            )}
        />
    ),
}

/**
 * A tooltip shows on hover and keyboard focus. It names the icon, or describes
 * it when `aria-label` or `aria-labelledby` already does.
 */
export const Tooltips: Story = {
    render: () => (
        <SchemaStory
            layout={inline}
            schema={[
                schemaIcon('heroicon-check-circle', {
                    color: 'success',
                    size: 'lg',
                    tooltip: 'All 24 tests passed',
                    extraAttributes: { 'aria-label': 'Tests passed' },
                }),
                schemaIcon('heroicon-exclamation-triangle', {
                    color: 'warning',
                    size: 'lg',
                    tooltip: 'Release notes missing',
                }),
                schemaIcon('heroicon-x-circle', {
                    color: 'danger',
                    size: 'lg',
                    tooltip: 'Deployment blocked',
                }),
            ]}
        />
    ),
}

/** Beside text of the same color, the icon takes the text's shade. An `aria-label` names an icon without a tooltip. */
export const BesideText: Story = {
    render: () => (
        <SchemaStory
            schema={[
                row('Passed', [
                    schemaIcon('heroicon-check-circle', { color: 'success' }),
                    text('All 24 tests passed', { color: 'success' }),
                ]),
                row('Blocked', [
                    schemaIcon('heroicon-x-circle', { color: 'danger' }),
                    text('Deployment blocked', { color: 'danger' }),
                ]),
                row('Labelled', [
                    schemaIcon('heroicon-shield-check', {
                        color: 'info',
                        extraAttributes: { 'aria-label': 'Verified' },
                    }),
                    text('ops@example.com'),
                ]),
            ]}
        />
    ),
}

/** Expressions swap the icon, color and tooltip in the browser as the form changes. */
export const FollowingFormState: Story = {
    render: () => {
        const approved: Expression = {
            eq: [{ state: 'approved' }, { value: true }],
        }
        const when = (then: string, otherwise: string): Expression => ({
            if: [approved, { value: then }, { value: otherwise }],
        })

        return (
            <SchemaStory
                schema={[
                    form(
                        [
                            checkbox('approved', 'Approve changes'),
                            schemaIcon(
                                'heroicon-clock',
                                {
                                    color: 'indigo',
                                    size: 'lg',
                                    tooltip: 'Awaiting review',
                                },
                                {
                                    expressions: {
                                        icon: when(
                                            'heroicon-check-circle',
                                            'heroicon-clock',
                                        ),
                                        color: when('success', 'indigo'),
                                        tooltip: when(
                                            'Approved',
                                            'Awaiting review',
                                        ),
                                    },
                                },
                            ),
                            text('Tick the box to approve.'),
                        ],
                        { approved: false },
                        { submitActionLabel: null },
                    ),
                ]}
            />
        )
    },
}
