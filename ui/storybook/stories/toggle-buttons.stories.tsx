import type { ToggleButtonsFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    component,
    form,
    options,
    SchemaStory,
    toggleButtons,
    toggleButtonsProps,
} from './support/schema'
import { rejectWith } from './support/server'

const statuses = options({
    draft: 'Draft',
    scheduled: 'Scheduled',
    published: 'Published',
})

const statusColors = {
    draft: 'info',
    scheduled: 'warning',
    published: 'success',
}

const statusIcons = {
    draft: 'heroicon-m-pencil',
    scheduled: 'heroicon-m-clock',
    published: 'heroicon-m-check-circle',
}

const boolean = {
    options: [
        { value: '1', label: 'Yes' },
        { value: '0', label: 'No' },
    ],
    colors: { 1: 'success', 0: 'danger' },
    icons: {
        1: 'forms::components.toggle-buttons.boolean.true',
        0: 'forms::components.toggle-buttons.boolean.false',
    },
    inline: true,
}

const technologies = options({
    tailwind: 'Tailwind CSS',
    alpine: 'Alpine.js',
    laravel: 'Laravel',
    livewire: 'Livewire',
    inertia: 'Inertia',
    react: 'React',
    vue: 'Vue',
    svelte: 'Svelte',
})

const meta = {
    title: 'Fields/Toggle Buttons',
    args: toggleButtonsProps('status', 'Status', {
        options: statuses,
        helperText: 'Press the chosen status again to clear it.',
    }),
    argTypes: {
        size: {
            control: 'inline-radio',
            options: ['xs', 'sm', 'md', 'lg', 'xl'],
        },
        gridDirection: { control: 'inline-radio', options: ['column', 'row'] },
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form([component('toggle-buttons', props)], {
                    status: props.multiple ? ['draft'] : 'draft',
                }),
            ]}
        />
    ),
} satisfies Meta<ToggleButtonsFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** The buttons stack in one column. Turn on `inline`, `grouped`, `multiple` or `fullWidth` in Controls. */
export const Playground: Story = {}

/** Each option takes its own color when it's chosen, and its icon before the label. */
export const ColorsAndIcons: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'Status', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            inline: true,
                        }),
                        toggleButtons('visibility', 'Visibility', {
                            options: options({
                                public: 'Public',
                                private: 'Private',
                            }),
                            colors: { public: 'gray', private: 'danger' },
                            icons: {
                                public: 'heroicon-m-globe-alt',
                                private: 'heroicon-m-lock-closed',
                            },
                            inline: true,
                        }),
                    ],
                    { status: 'scheduled', visibility: 'public' },
                ),
            ]}
        />
    ),
}

/** Only the icons show, and each label stays the button's accessible name. */
export const HiddenLabels: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'Status', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            tooltips: {
                                draft: 'Draft',
                                scheduled: 'Scheduled',
                                published: 'Published',
                            },
                            hiddenButtonLabels: true,
                            inline: true,
                        }),
                        toggleButtons('alignment', 'Alignment', {
                            options: options({
                                start: 'Start',
                                center: 'Center',
                                end: 'End',
                            }),
                            icons: {
                                start: 'heroicon-m-bars-3-bottom-left',
                                center: 'heroicon-m-bars-3',
                                end: 'heroicon-m-bars-3-bottom-right',
                            },
                            hiddenButtonLabels: true,
                            grouped: true,
                            required: true,
                        }),
                    ],
                    { status: 'published', alignment: 'start' },
                ),
            ]}
        />
    ),
}

/** A disabled option with a tooltip stays focusable, so its tooltip can say why. */
export const Tooltips: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'Status', {
                            options: [
                                ...statuses,
                                {
                                    value: 'archived',
                                    label: 'Archived',
                                    disabled: true,
                                },
                                {
                                    value: 'deleted',
                                    label: 'Deleted',
                                    disabled: true,
                                },
                            ],
                            colors: statusColors,
                            tooltips: {
                                draft: 'Only editors can see it.',
                                scheduled: 'Publishes at the chosen time.',
                                published: 'Everyone can see it.',
                                archived: 'Only admins can archive posts.',
                            },
                            inline: true,
                        }),
                    ],
                    { status: 'draft' },
                ),
            ]}
        />
    ),
}

export const Sizes: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    (['xs', 'sm', 'md', 'lg', 'xl'] as const).map((size) =>
                        toggleButtons(size, `Size ${size}`, {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            inline: true,
                            size,
                        }),
                    ),
                    {
                        xs: 'draft',
                        sm: 'scheduled',
                        md: 'published',
                        lg: 'draft',
                        xl: 'scheduled',
                    },
                ),
            ]}
        />
    ),
}

/** A yes or no choice, with the icons and colors of a boolean field. */
export const Boolean: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('featured', 'Featured', boolean),
                        toggleButtons('commentable', 'Allow comments', {
                            ...boolean,
                            grouped: true,
                        }),
                    ],
                    { featured: '1', commentable: '0' },
                ),
            ]}
        />
    ),
}

/** The buttons sit in a row that wraps, and `columns` is ignored. */
export const Inline: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('technology', 'Technology', {
                            options: technologies,
                            inline: true,
                        }),
                    ],
                    { technology: 'laravel' },
                ),
            ]}
        />
    ),
}

/** The buttons join into one segmented control. */
export const Grouped: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'Status', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            grouped: true,
                        }),
                        toggleButtons('view', 'View', {
                            options: options({
                                list: 'List',
                                grid: 'Grid',
                                calendar: 'Calendar',
                                timeline: 'Timeline',
                            }),
                            grouped: true,
                            required: true,
                            size: 'sm',
                        }),
                    ],
                    { status: 'published', view: 'list' },
                ),
            ]}
        />
    ),
}

/** The buttons stretch across the field, whether stacked, inline or grouped. */
export const FullWidth: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('stacked', 'Stacked', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            fullWidth: true,
                        }),
                        toggleButtons('inline', 'Inline', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            inline: true,
                            fullWidth: true,
                        }),
                        toggleButtons('grouped', 'Grouped', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            grouped: true,
                            fullWidth: true,
                        }),
                    ],
                    {
                        stacked: 'draft',
                        inline: 'scheduled',
                        grouped: 'published',
                    },
                ),
            ]}
        />
    ),
}

/** Several buttons stay pressed, and the value lists them in the options' order. */
export const Multiple: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('technologies', 'Technologies', {
                            options: technologies,
                            multiple: true,
                            inline: true,
                        }),
                        toggleButtons('days', 'Days', {
                            options: options({
                                mon: 'Mon',
                                tue: 'Tue',
                                wed: 'Wed',
                                thu: 'Thu',
                                fri: 'Fri',
                            }),
                            multiple: true,
                            grouped: true,
                            required: true,
                        }),
                    ],
                    {
                        technologies: ['laravel', 'react'],
                        days: ['mon', 'wed'],
                    },
                ),
            ]}
        />
    ),
}

/** Buttons fill down each column by default; `gridDirection: 'row'` fills across rows. */
export const Columns: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        toggleButtons('technology', 'Technology', {
                            options: technologies,
                            columns: { default: 2, md: 4 },
                        }),
                        toggleButtons('row_technology', 'Technology in rows', {
                            options: technologies,
                            columns: { default: 2, md: 4 },
                            gridDirection: 'row',
                            fullWidth: true,
                        }),
                    ],
                    { technology: 'laravel', row_technology: 'inertia' },
                ),
            ]}
        />
    ),
}

/** A required single choice works like radio buttons: arrow keys choose, and pressing again keeps the choice. */
export const Required: Story = {
    parameters: {
        server: rejectWith({ priority: 'Choose a priority.' }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('priority', 'Priority', {
                            options: options({
                                low: 'Low',
                                medium: 'Medium',
                                high: 'High',
                            }),
                            colors: { high: 'danger' },
                            required: true,
                            inline: true,
                            helperText: 'Use the arrow keys to change it.',
                        }),
                    ],
                    { priority: null },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}

export const Disabled: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'Status', {
                            options: statuses,
                            colors: statusColors,
                            icons: statusIcons,
                            inline: true,
                            disabled: true,
                        }),
                        toggleButtons('alignment', 'Alignment', {
                            options: options({
                                start: 'Start',
                                center: 'Center',
                                end: 'End',
                            }),
                            grouped: true,
                            disabled: true,
                        }),
                    ],
                    { status: 'published', alignment: 'center' },
                ),
            ]}
        />
    ),
}

export const Arabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        toggleButtons('status', 'الحالة', {
                            options: options({
                                draft: 'مسودة',
                                scheduled: 'مجدولة',
                                published: 'منشورة',
                            }),
                            colors: statusColors,
                            icons: statusIcons,
                            inline: true,
                        }),
                        toggleButtons('view', 'العرض', {
                            options: options({
                                list: 'قائمة',
                                grid: 'شبكة',
                                calendar: 'تقويم',
                            }),
                            icons: {
                                list: 'heroicon-m-list-bullet',
                                grid: 'heroicon-m-squares-2x2',
                                calendar: 'heroicon-m-calendar',
                            },
                            grouped: true,
                            required: true,
                        }),
                        toggleButtons('featured', 'مميزة', {
                            ...boolean,
                            options: [
                                { value: '1', label: 'نعم' },
                                { value: '0', label: 'لا' },
                            ],
                            grouped: true,
                        }),
                    ],
                    { status: 'published', view: 'list', featured: '1' },
                ),
            ]}
        />
    ),
}
