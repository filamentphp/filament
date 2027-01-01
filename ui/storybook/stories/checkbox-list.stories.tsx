import {
    type CheckboxListFieldProps,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    checkboxList,
    checkboxListProps,
    component,
    form,
    options,
    SchemaStory,
} from './support/schema'
import { rejectWith } from './support/server'

const technologies = options({
    tailwind: 'Tailwind CSS',
    alpine: 'Alpine.js',
    laravel: 'Laravel',
    livewire: 'Laravel Livewire',
    inertia: 'Inertia',
    react: 'React',
    vue: 'Vue',
    svelte: 'Svelte',
})

const labels = options({
    bug: 'Bug',
    feature: 'Feature',
    enhancement: 'Enhancement',
    documentation: 'Documentation',
    design: 'Design',
    testing: 'Testing',
    security: 'Security',
    performance: 'Performance',
})

const permissions = options({
    view_posts: 'View posts',
    create_posts: 'Create posts',
    edit_posts: 'Edit posts',
    publish_posts: 'Publish posts',
    delete_posts: 'Delete posts',
    view_comments: 'View comments',
    moderate_comments: 'Moderate comments',
    manage_users: 'Manage users',
    manage_billing: 'Manage billing',
    view_audit_log: 'View audit log',
})

const roleDescriptions = {
    editor: 'Writes, edits and publishes posts.',
    moderator: 'Reviews and removes comments.',
    billing: 'Manages invoices and payment methods.',
}

const roles = options({
    editor: 'Editor',
    moderator: 'Moderator',
    billing: 'Billing manager',
})

const meta = {
    title: 'Fields/Checkbox List',
    args: checkboxListProps('technologies', 'Technologies', {
        options: technologies,
        helperText: 'Choose every technology the project uses.',
        searchable: true,
        bulkToggleable: true,
        columns: { default: 1, sm: 2 },
    }),
    argTypes: {
        gridDirection: { control: 'inline-radio', options: ['column', 'row'] },
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form([component('checkbox-list', props)], {
                    technologies: ['laravel', 'react'],
                }),
            ]}
        />
    ),
} satisfies Meta<CheckboxListFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/** Turn on `searchable` or `bulkToggleable`, or set `columns`, in Controls. */
export const Playground: Story = {}

export const Descriptions: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkboxList('roles', 'Roles', {
                            options: roles,
                            descriptions: roleDescriptions,
                        }),
                    ],
                    { roles: ['editor'] },
                ),
            ]}
        />
    ),
}

/** Options fill down each column by default; `gridDirection: 'row'` fills across rows. */
export const Columns: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        checkboxList('labels', 'Labels', {
                            options: labels,
                            columns: { default: 2, md: 4 },
                        }),
                        checkboxList('row_labels', 'Labels in rows', {
                            options: labels,
                            columns: { default: 2, md: 4 },
                            gridDirection: 'row',
                        }),
                    ],
                    { labels: ['bug', 'design'], row_labels: ['feature'] },
                ),
            ]}
        />
    ),
}

/** Search keeps hidden options checked. Select all and deselect all change only the options the search shows. */
export const SearchAndBulkToggles: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                form(
                    [
                        checkboxList('permissions', 'Permissions', {
                            options: permissions,
                            searchable: true,
                            bulkToggleable: true,
                            columns: { default: 1, md: 2 },
                        }),
                    ],
                    { permissions: ['view_posts', 'view_comments'] },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    parameters: {
        server: rejectWith({ labels: 'Choose at least two labels.' }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkboxList('labels', 'Labels', {
                            options: labels.slice(0, 4),
                            required: true,
                            minItems: 2,
                        }),
                        checkboxList('permissions', 'Permissions', {
                            options: [
                                { value: 'view_posts', label: 'View posts' },
                                { value: 'edit_posts', label: 'Edit posts' },
                                {
                                    value: 'manage_billing',
                                    label: 'Manage billing (owner only)',
                                    disabled: true,
                                },
                            ],
                            bulkToggleable: true,
                        }),
                        checkboxList('channels', 'Notification channels', {
                            options: options({
                                email: 'Email',
                                sms: 'SMS',
                                push: 'Push',
                            }),
                            maxItems: 2,
                            helperText: 'Choose up to two channels.',
                        }),
                        checkboxList('locked', 'Regions', {
                            options: options({
                                eu: 'Europe',
                                us: 'United States',
                            }),
                            disabled: true,
                        }),
                    ],
                    {
                        labels: [],
                        permissions: ['manage_billing'],
                        channels: ['email', 'push'],
                        locked: ['eu'],
                    },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}

/** The server sends sanitized HTML for labels and descriptions the developer marked as safe. */
export const HtmlLabels: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        checkboxList('notifications', 'Notifications', {
                            options: [
                                {
                                    value: 'mentions',
                                    label: {
                                        html: '<strong>Mentions</strong>',
                                        plain: 'Mentions',
                                    },
                                },
                                {
                                    value: 'digest',
                                    label: {
                                        html: 'Weekly <em>digest</em>',
                                        plain: 'Weekly digest',
                                    },
                                },
                            ],
                            descriptions: {
                                mentions: {
                                    html: 'When someone writes <code>@you</code>.',
                                    plain: 'When someone writes @you.',
                                },
                            },
                        }),
                    ],
                    { notifications: ['mentions'] },
                ),
            ]}
        />
    ),
}

export const Arabic: Story = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-forms::components.checkbox_list.actions.select_all.label':
                    'تحديد الكل',
                'filament-forms::components.checkbox_list.actions.deselect_all.label':
                    'إلغاء تحديد الكل',
            }}
        >
            <SchemaStory
                wide
                schema={[
                    form(
                        [
                            checkboxList('permissions', 'الصلاحيات', {
                                options: options({
                                    view_posts: 'عرض المقالات',
                                    create_posts: 'إنشاء المقالات',
                                    edit_posts: 'تعديل المقالات',
                                    publish_posts: 'نشر المقالات',
                                    delete_posts: 'حذف المقالات',
                                    manage_users: 'إدارة المستخدمين',
                                }),
                                descriptions: {
                                    publish_posts:
                                        'يجعل المقالات مرئية للجميع.',
                                },
                                searchable: true,
                                bulkToggleable: true,
                                searchPrompt: 'ابدأ الكتابة للبحث',
                                noSearchResultsMessage:
                                    'لا توجد خيارات مطابقة لبحثك.',
                                columns: { default: 1, md: 2 },
                            }),
                        ],
                        { permissions: ['view_posts', 'publish_posts'] },
                    ),
                ]}
            />
        </TranslationProvider>
    ),
}
