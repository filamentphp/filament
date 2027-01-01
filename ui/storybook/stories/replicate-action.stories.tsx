import { TranslationProvider, useTranslations } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import arabic from '../../../laravel-rust/filament/src/lang/ar.json'
import english from '../../../laravel-rust/filament/src/lang/en.json'
import {
    button,
    form,
    inline,
    SchemaStory,
    slot,
    textInput,
} from './support/schema'
import type { MethodRequest } from './support/server'

function ReplicateProject({ rtl }: { rtl: boolean }) {
    const t = useTranslations()
    const submit = t(
        'filament-actions::replicate.single.modal.actions.replicate.label',
    )
    const cancel = t('filament-actions::modal.actions.cancel.label')
    const editor = form(
        [
            textInput('name', rtl ? 'الاسم' : 'Name', { required: true }),
            textInput('brief.summary', rtl ? 'الملخص' : 'Brief summary'),
        ],
        {
            name: rtl ? 'إطلاق الموقع (copy)' : 'Website launch (copy)',
            'brief.summary': rtl
                ? 'تحديث الموقع قبل إطلاق المنتج.'
                : 'Refresh the website before the product launch.',
        },
        { submitActionLabel: null },
    )

    return (
        <SchemaStory
            layout={inline}
            schema={[
                button(
                    t('filament-actions::replicate.single.label'),
                    {
                        actionName: 'replicate',
                        surface: 'modal',
                        color: 'gray',
                    },
                    {
                        key: 'actions.replicate',
                        surfaces: {
                            modal: {
                                key: 'modal',
                                applyForm: 'form',
                                unsavedChangesAlert: false,
                                props: {
                                    width: 'lg',
                                    heading: t(
                                        'filament-actions::replicate.single.modal.heading',
                                        {
                                            label: rtl
                                                ? 'إطلاق الموقع'
                                                : 'Website launch',
                                        },
                                    ),
                                    description: null,
                                    submitActionLabel: submit,
                                    cancelActionLabel: cancel,
                                },
                                content: {
                                    schema: [
                                        editor,
                                        slot('footer', [
                                            button(submit, { submit: 'form' }),
                                            button(cancel, {
                                                close: true,
                                                color: 'gray',
                                            }),
                                        ]),
                                    ],
                                },
                            },
                        },
                    },
                ),
            ]}
        />
    )
}

const meta = {
    title: 'Actions/Replicate action',
    render: (_, { globals }) => {
        const rtl = globals.direction === 'rtl'

        return (
            <TranslationProvider
                locale={rtl ? 'ar' : 'en'}
                direction={globals.direction}
                translations={rtl ? arabic : english}
            >
                <ReplicateProject rtl={rtl} />
            </TranslationProvider>
        )
    },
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
} satisfies Meta

export default meta

export const WithForm: StoryObj<typeof meta> = {}

export const Arabic: StoryObj<typeof meta> = {
    globals: { direction: 'rtl' },
}
