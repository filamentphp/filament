import {
    type BuilderFieldProps,
    type FormValue,
    registerComponents,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    component,
    form,
    repeaterProps,
    SchemaStory,
    slot,
    textInput,
} from './support/schema'
import type { MethodRequest, Server } from './support/server'

registerComponents({
    heading: ({ text }: { text: string }) => <h2>{text}</h2>,
    details: ({ text }: { text: string }) => (
        <details>
            <summary>Visiting hours</summary>
            {text}
        </details>
    ),
})

const blocks = [
    { name: 'heading', label: 'Heading', icon: 'heroicon-h1', group: 'Text' },
    {
        name: 'paragraph',
        label: 'Paragraph',
        icon: 'heroicon-bars-3-bottom-left',
        group: 'Text',
    },
    {
        name: 'quote',
        label: 'Quote',
        icon: 'heroicon-chat-bubble-left',
        group: 'Text',
    },
    {
        name: 'details',
        label: 'Visiting hours',
        icon: 'heroicon-clock',
        group: 'Visitor information',
    },
    {
        name: 'address',
        label: 'Address',
        icon: 'heroicon-map-pin',
        group: 'Visitor information',
    },
    {
        name: 'phone',
        label: 'Phone number',
        icon: 'heroicon-phone',
        group: 'Visitor information',
    },
]

const draft = {
    body: ['intro', 'hours'],
    'body.intro.type': 'heading',
    'body.intro.data.text': 'The sculpture garden',
    'body.hours.type': 'details',
    'body.hours.data.text': 'Tuesday to Sunday, 10 am to 5 pm',
}

type State = Record<string, FormValue>

function example(settings: Partial<BuilderFieldProps>, arabic = false) {
    const props: BuilderFieldProps = {
        ...repeaterProps('body', arabic ? 'المحتوى' : 'Page content'),
        itemIdentity: 'type',
        itemNumbers: true,
        addBetween: true,
        collapsible: true,
        cloneable: true,
        blockLabels: true,
        blockPreviews: false,
        interactiveBlockPreviews: false,
        searchable: true,
        searchPrompt: arabic ? 'ابحث عن وحدة' : 'Search blocks',
        noSearchResultsMessage: arabic ? 'لا توجد نتائج' : 'No matching blocks',
        blockPickerColumns: { md: 2 },
        blockPickerWidth: 'md',
        blocks,
        ...settings,
    }
    const action = (
        operation: 'edit' | 'add' | 'addBetween',
        item?: string,
    ) => {
        const editing = operation === 'edit'
        const between = operation === 'addBetween'
        const owner = item ? `form.body.${item}` : 'form.body'
        const name = `${operation}Button`
        const label = {
            edit: arabic ? 'تعديل' : 'Edit',
            addBetween: arabic ? 'إدراج بين' : 'Insert between',
            add: arabic ? 'إضافة وحدة' : 'Add block',
        }[operation]
        return slot(name, [
            button(
                label,
                {
                    color: editing || between ? 'gray' : 'primary',
                    outlined: editing || between,
                    icon: editing ? null : 'heroicon-plus',
                    trigger: editing || between ? 'iconButton' : 'button',
                    tooltip: editing || between ? label : null,
                    surface: props.blockPreviews ? 'modal' : null,
                    action: editing
                        ? null
                        : {
                              method: 'action',
                              writing: true,
                              repeaterOperation: operation,
                          },
                },
                {
                    key: `${owner}.@${name}.button`,
                    surfaces: props.blockPreviews
                        ? {
                              modal: {
                                  key: 'modal',
                                  applyForm: 'editor',
                                  unsavedChangesAlert: false,
                                  props: {
                                      heading: editing
                                          ? 'Edit block'
                                          : 'Add block',
                                      description: null,
                                      submitActionLabel: 'Apply',
                                      cancelActionLabel: 'Cancel',
                                  },
                              },
                          }
                        : undefined,
                },
            ),
        ])
    }
    const field = (state: State) =>
        component('builder', props, {
            key: 'form.body',
            schema: [
                ...(state.body as string[]).map((item) => {
                    const path = `body.${item}`
                    const type = state[`${path}.type`]
                    const block = props.blocks.find(
                        (block) => block.name === type,
                    )!
                    return component(
                        'builder-item',
                        {
                            item,
                            visible: true,
                            label: block.label,
                            icon: block.icon,
                            preview:
                                type === 'heading' || type === 'details'
                                    ? type
                                    : null,
                        },
                        {
                            key: `form.${path}`,
                            schema: [
                                textInput(
                                    `${path}.data.text`,
                                    arabic ? 'النص' : 'Text',
                                    {},
                                    { key: `form.${path}.data.text` },
                                ),
                                action('addBetween', item),
                                ...(props.blockPreviews
                                    ? [action('edit', item)]
                                    : []),
                            ],
                        },
                    )
                }),
                action('add'),
            ],
        })
    const server: Server = ({
        method,
        component: key,
        arguments: input,
        state,
    }) => {
        const body = state.body as string[]
        const item =
            typeof input.item === 'string' ? input.item : key.split('.')[2]
        const editing = key.includes('@editButton')
        const path = `body.${item}.data.text`
        if (method === 'prepareSurface')
            return {
                result: {
                    schema: [
                        form(
                            [
                                textInput(
                                    'text',
                                    'Text',
                                    { required: true },
                                    { key: 'editor.text' },
                                ),
                            ],
                            { text: editing ? state[path] : '' },
                            { key: 'editor', submitActionLabel: null },
                        ),
                        slot('footer', [
                            button('Apply', { submit: 'editor' }),
                            button('Cancel', { close: true, color: 'gray' }),
                        ]),
                    ],
                },
            }
        const request = input.request as MethodRequest | undefined
        if (method === 'reorder') state.body = input.items as string[]
        else if (method === 'delete') body.splice(body.indexOf(item), 1)
        else if (editing && request) state[path] = request.state.text
        else if (
            method === 'clone' ||
            method === 'action' ||
            method === 'applySurface'
        ) {
            const copy = method === 'clone'
            const next = crypto.randomUUID()
            const mount = (input.mount ?? input) as { block: string }
            state[`body.${next}.type`] = copy
                ? state[`body.${item}.type`]
                : mount.block
            state[`body.${next}.data.text`] = copy
                ? state[path]
                : (request?.state.text ?? '')
            body.splice(
                body.includes(item) ? body.indexOf(item) + 1 : body.length,
                0,
                next,
            )
        }
        return {
            result: request
                ? {
                      result: null,
                      submitted: { state: request.state, schema: [] },
                      completion: { close: true },
                  }
                : true,
            state,
            nodes: { 'form.body': field(state) },
        }
    }
    const values = arabic
        ? {
              ...draft,
              'body.intro.data.text': 'حديقة المنحوتات',
              'body.hours.data.text':
                  'من الثلاثاء إلى الأحد، من العاشرة صباحًا حتى الخامسة مساءً',
          }
        : draft
    return {
        parameters: { server },
        render: () => (
            <SchemaStory
                schema={[
                    form([field(values)], values, { submitActionLabel: null }),
                ]}
            />
        ),
    }
}

export default { title: 'Fields/Builder' } satisfies Meta

export const Inline: StoryObj = example({})
export const Previews: StoryObj = example({ blockPreviews: true })
export const InteractivePreviews: StoryObj = example({
    blockPreviews: true,
    interactiveBlockPreviews: true,
})
export const MoveButtons: StoryObj = example({
    reorderableWithButtons: true,
    reorderableWithDragAndDrop: false,
    itemNumbers: false,
    searchable: false,
    blockPickerWidth: null,
    blockPickerColumns: { default: 1 },
})

const arabic = example(
    {
        blocks: blocks.map((block, index) => ({
            ...block,
            group: index < 3 ? 'النص' : 'معلومات الزوار',
            label: [
                'عنوان',
                'فقرة',
                'اقتباس',
                'ساعات الزيارة',
                'الموقع',
                'رقم الهاتف',
            ][index],
        })),
    },
    true,
)

export const Arabic: StoryObj = {
    globals: { direction: 'rtl' },
    parameters: arabic.parameters,
    render: () => (
        <TranslationProvider
            locale="ar"
            direction="rtl"
            translations={{
                'filament-forms::components.select.announcements.results':
                    ':count نتيجة|نتيجة واحدة|نتيجتان|:count نتائج|:count نتيجة|:count نتيجة',
                'filament-forms::components.builder.item_position':
                    'الوحدة :position من :label',
                'filament-forms::components.builder.item_actions':
                    'إجراءات :position',
                'filament-forms::components.builder.between_items':
                    'الوحدتين :first و:second من :label',
                'filament-forms::components.builder.actions.collapse_all.label':
                    'طي الكل',
                'filament-forms::components.builder.actions.expand_all.label':
                    'توسيع الكل',
                'filament-forms::components.builder.actions.collapse.label':
                    'طي',
                'filament-forms::components.builder.actions.expand.label':
                    'توسيع',
                'filament-forms::components.builder.actions.clone.label': 'نسخ',
                'filament-forms::components.builder.actions.delete.label':
                    'حذف',
                'filament-forms::components.builder.actions.reorder.label':
                    'نقل',
                'filament-forms::components.builder.actions.move_up.label':
                    'نقل لأعلى',
                'filament-forms::components.builder.actions.move_down.label':
                    'نقل لأسفل',
                'filament-forms::components.builder.reordering.drag':
                    'اسحب لإعادة الترتيب',
                'filament-forms::components.builder.reordering.item': 'وحدة',
                'filament-forms::components.builder.reordering.instructions':
                    'اضغط على مفتاح المسافة للالتقاط، واستخدم مفاتيح الأسهم للتحريك، ثم اضغط على المسافة للإفلات أو Escape للإلغاء.',
                'filament::components/reorder.grab':
                    'تم التقاط :label، الموضع :position من :total.',
                'filament::components/reorder.move':
                    ':label، الموضع :position من :total.',
                'filament::components/reorder.drop':
                    'تم وضع :label في الموضع :position من :total.',
                'filament::components/reorder.cancel':
                    'تمت إعادة :label إلى الموضع :position من :total.',
            }}
        >
            {arabic.render()}
        </TranslationProvider>
    ),
}
