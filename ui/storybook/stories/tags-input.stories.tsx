import {
    type TagsInputFieldProps,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { textControls } from './support/layout'
import { form, SchemaStory, tagsInput } from './support/schema'
import { rejectWith } from './support/server'

const tags = ['laravel', 'react', 'inertia']

const meta = {
    title: 'Fields/Tags input',
    args: {
        placeholder: 'New tag',
        helperText: 'Press Enter or type a comma to add a tag.',
        suggestions: ['filament', 'laravel', 'livewire', 'php', 'react'],
        splitKeys: [',', 'Tab'],
        tagPrefix: null,
        tagSuffix: null,
        color: 'primary',
        reorderable: true,
        required: false,
        disabled: false,
        readOnly: false,
    },
    argTypes: {
        ...textControls('placeholder', 'helperText', 'tagPrefix', 'tagSuffix'),
        color: {
            control: 'select',
            options: [
                'primary',
                'gray',
                'success',
                'warning',
                'danger',
                'info',
            ],
        },
    },
    render: (props) => (
        <SchemaStory
            schema={[form([tagsInput('tags', 'Tags', props)], { tags })]}
        />
    ),
} satisfies Meta<Partial<TagsInputFieldProps>>

export default meta
type Story = StoryObj<typeof meta>

/** Tags add, move and delete in the browser. Suggestions skip tags already added. */
export const Playground: Story = {}

export const Empty: Story = {
    render: (props) => (
        <SchemaStory
            schema={[form([tagsInput('tags', 'Tags', props)], { tags: [] })]}
        />
    ),
}

/** The prefix and suffix show on each tag, but aren't part of its value. */
export const Affixes: Story = {
    args: { tagPrefix: '#', color: 'gray', suggestions: [] },
}

export const Disabled: Story = { args: { disabled: true, placeholder: null } }

export const ReadOnly: Story = { args: { readOnly: true, placeholder: null } }

/** A rule on each tag marks the field with its first failure. */
export const TagRules: Story = {
    parameters: {
        server: rejectWith({
            tags: 'The tags field must not be greater than 10 characters.',
        }),
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form([tagsInput('tags', 'Tags', props)], {
                    tags: [...tags, 'a-very-long-tag'],
                }),
            ]}
        />
    ),
}

export const Arabic: Story = {
    globals: { direction: 'rtl' },
    render: (props) => (
        <TranslationProvider
            locale="ar"
            translations={{
                'filament-forms::components.tags_input.actions.delete.label':
                    'حذف :tag',
                'filament-forms::components.tags_input.reordering.drag':
                    'اسحب لإعادة الترتيب',
                'filament-forms::components.tags_input.reordering.instructions':
                    'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
                'filament-forms::components.tags_input.reordering.position':
                    ':label، الموضع :position من :count',
                'filament-forms::components.tags_input.suggestions':
                    ':count اقتراح|اقتراح واحد|اقتراحان|:count اقتراحات|:count اقتراحًا|:count اقتراح',
                'filament-forms::components.tags_input.tag_added':
                    'تمت الإضافة: :tag',
                'filament-forms::components.tags_input.tag_removed':
                    'تمت الإزالة: :tag',
            }}
        >
            <SchemaStory
                schema={[
                    form(
                        [
                            tagsInput('tags', 'الوسوم', {
                                ...props,
                                placeholder: 'كلمة مفتاحية جديدة',
                                helperText: null,
                                suggestions: ['لارافيل', 'فيلامنت', 'رياكت'],
                            }),
                        ],
                        { tags: ['لارافيل', 'php', 'إنرشيا'] },
                        { submitActionLabel: 'حفظ' },
                    ),
                ]}
            />
        </TranslationProvider>
    ),
}
