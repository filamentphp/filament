import { TranslationProvider, useTranslations } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import arabic from '../../../laravel-rust/filament/src/lang/ar.json'
import {
    button,
    checkbox,
    component,
    fileUploadProps,
    form,
    inline,
    options,
    SchemaStory,
    select,
    slot,
} from './support/schema'
import type { MethodRequest } from './support/server'

function ImportProducts({ rtl }: { rtl: boolean }) {
    const t = useTranslations()
    const key = 'actions.import'
    const submit = t('filament-actions::import.modal.actions.import.label')
    const cancel = t('filament-actions::modal.actions.cancel.label')
    const columns = options({ SKU: 'SKU', Product: 'Product', Price: 'Price' })
    const mapping = (name: string, label: string, required = false) =>
        select(`columnMap.${name}`, label, {
            inlineLabel: true,
            required,
            options: columns,
            placeholder: t(
                'filament-actions::import.modal.form.columns.placeholder',
            ),
        })
    const editor = form(
        [
            component(
                'file-upload',
                fileUploadProps(
                    'file',
                    t('filament-actions::import.modal.form.file.label'),
                    {
                        uploadTarget: key,
                        exampleCsv:
                            '\uFEFFSKU,Product,Price\r\nA101,Oak desk,245\r\n',
                        acceptedFileTypes: ['text/csv'],
                        placeholder: t(
                            'filament-actions::import.modal.form.file.placeholder',
                        ),
                        required: true,
                        withFileNames: true,
                    },
                ),
                { key: 'form.file' },
            ),
            component(
                'fieldset',
                {
                    label: t(
                        'filament-actions::import.modal.form.columns.label',
                    ),
                },
                {
                    hiddenWhen: { eq: [{ state: 'file' }, { value: null }] },
                    schema: [
                        mapping('sku', rtl ? 'رمز المنتج' : 'SKU', true),
                        mapping(
                            'name',
                            rtl ? 'اسم المنتج' : 'Product name',
                            true,
                        ),
                        mapping('price', rtl ? 'السعر' : 'Price'),
                    ],
                },
            ),
            checkbox(
                'updateExisting',
                rtl ? 'تحديث المنتجات الموجودة' : 'Update existing products',
            ),
        ],
        {
            file: { reference: 'products.csv', name: 'products.csv' },
            'columnMap.sku': 'SKU',
            'columnMap.name': 'Product',
            'columnMap.price': null,
            updateExisting: false,
        },
        { submitActionLabel: null },
    )
    const action = button(
        t('filament-actions::import.label'),
        {
            actionName: 'import',
            surface: 'modal',
            icon: 'heroicon-arrow-up-tray',
            color: 'gray',
        },
        {
            key,
            surfaces: {
                modal: {
                    key: 'modal',
                    applyForm: 'form',
                    unsavedChangesAlert: false,
                    props: {
                        width: 'lg',
                        heading: t('filament-actions::import.modal.heading', {
                            label: rtl ? 'المنتجات' : 'products',
                        }),
                        description: null,
                        submitActionLabel: submit,
                        cancelActionLabel: cancel,
                    },
                    content: {
                        schema: [
                            editor,
                            slot('footer', [
                                button(submit, { submit: 'form' }),
                                button(cancel, { close: true, color: 'gray' }),
                            ]),
                        ],
                    },
                },
            },
        },
    )

    return <SchemaStory schema={[action]} layout={inline} />
}

const meta = {
    title: 'Actions/Import action',
    render: (_, { globals }) => {
        const rtl = globals.direction === 'rtl'
        return (
            <TranslationProvider
                locale={rtl ? 'ar' : 'en'}
                direction={globals.direction}
                translations={rtl ? arabic : {}}
            >
                <ImportProducts rtl={rtl} />
            </TranslationProvider>
        )
    },
} satisfies Meta

export default meta

/** A file is already selected so you can adjust its column matches without an upload endpoint. */
export const ColumnMapping: StoryObj<typeof meta> = {
    parameters: {
        server: ({ arguments: input }: MethodRequest) => ({
            result: {
                result: null,
                submitted: {
                    state: (input.request as MethodRequest).state,
                    schema: [],
                },
                completion: { close: true },
            },
        }),
    },
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button'))
    },
}
