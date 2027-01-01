import {
    Button,
    Confirmation,
    Modal,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryContext, StoryObj } from '@storybook/react-vite'
import { type ComponentProps, useState } from 'react'
import { within } from 'storybook/test'

import { textControls } from './support/layout'
import {
    button,
    form,
    options,
    SchemaStory,
    select,
    slot,
    textInput,
} from './support/schema'
import { delay } from './support/server'

type ModalStoryProps = Omit<
    ComponentProps<typeof Modal>,
    'children' | 'trigger'
>

const openModal = async ({ canvas, userEvent }: StoryContext) => {
    await userEvent.click(canvas.getByRole('button', { name: 'Open' }))
}

const meta = {
    title: 'Overlays/Modal',
    args: {
        heading: 'Invite teammates',
        description: 'They will get an email with a link to join Acme.',
        eyebrow: null,
        icon: null,
        width: 'lg',
        alignment: 'start',
        slideOver: false,
        slideOverPosition: 'end',
        stickyHeader: false,
        stickyFooter: false,
        closeButton: true,
        closeByClickingAway: true,
        closeByEscaping: true,
        alert: false,
    },
    argTypes: {
        ...textControls('description', 'eyebrow', 'icon'),
        width: {
            control: 'select',
            options: [
                'xs',
                'sm',
                'md',
                'lg',
                'xl',
                '2xl',
                '3xl',
                '5xl',
                'screen',
            ],
        },
        alignment: { control: 'inline-radio', options: ['start', 'center'] },
        slideOverPosition: {
            control: 'inline-radio',
            options: ['start', 'end'],
        },
    },
    render: (props) => (
        <Modal {...props} trigger={<Button>Open</Button>}>
            <SchemaStory
                schema={[
                    form(
                        [
                            textInput('emails', 'Email addresses', {
                                placeholder:
                                    'ada@example.com, grace@example.com',
                            }),
                            select('role', 'Role', {
                                options: options({
                                    member: 'Member',
                                    admin: 'Admin',
                                    owner: 'Owner',
                                }),
                            }),
                        ],
                        { emails: '', role: 'member' },
                        { submitActionLabel: 'Send invites' },
                    ),
                ]}
            />
        </Modal>
    ),
    play: openModal,
} satisfies Meta<ModalStoryProps>

export default meta
type Story = StoryObj<typeof meta>

/** A modal around a schema form. Change its presentation in Controls. */
export const Playground: Story = {}

export const AttachMember: Story = {
    args: { heading: 'إرفاق عضو', description: null },
    globals: { direction: 'rtl' },
    render: (props) => (
        <TranslationProvider
            locale="ar"
            direction="rtl"
            translations={{
                'filament::components/modal.actions.close.label':
                    'إغلاق مربع الحوار',
                'filament-forms::components.select.actions.clear.label':
                    'مسح :label',
                'filament-forms::components.select.search_label':
                    'البحث في :label',
                'filament-forms::components.select.search_placeholder': 'بحث…',
                'filament-forms::components.select.announcements.no_results':
                    'لا توجد نتائج',
                'filament-forms::components.select.announcements.results':
                    ':count نتيجة|نتيجة واحدة|نتيجتان|:count نتائج|:count نتيجة|:count نتيجة',
            }}
        >
            <Modal {...props} trigger={<Button>إرفاق عضو</Button>}>
                <SchemaStory
                    schema={[
                        form(
                            [
                                select('recordId', 'العضو', {
                                    required: true,
                                    searchable: true,
                                    placeholder: 'اختر خيارًا',
                                    noSearchResultsMessage:
                                        'لا توجد خيارات مطابقة لبحثك.',
                                    options: options({ 1: 'سارة', 2: 'عمر' }),
                                }),
                                select('role', 'الدور', {
                                    required: true,
                                    native: true,
                                    placeholder: 'اختر خيارًا',
                                    options: options({
                                        manager: 'مدير',
                                        contributor: 'مساهم',
                                    }),
                                }),
                            ],
                            { recordId: '1', role: 'manager' },
                            { submitActionLabel: 'إرفاق' },
                        ),
                    ]}
                />
            </Modal>
        </TranslationProvider>
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'إرفاق عضو' }))
    },
}

export const SlideOver: Story = {
    args: {
        heading: 'Project history',
        description: 'Every change to this project, newest first.',
        slideOver: true,
        width: 'md',
    },
    render: (props) => (
        <Modal {...props} trigger={<Button>Open</Button>}>
            <ol className="story-stack">
                {Array.from({ length: 30 }, (_, index) => (
                    <li key={index}>
                        Revision {30 - index}: updated by{' '}
                        {['Ada', 'Grace', 'Linus'][index % 3]}
                    </li>
                ))}
            </ol>
            <div className="fi-modal-footer">
                <Button color="gray">Export history</Button>
            </div>
        </Modal>
    ),
}

export const WithIcon: Story = {
    args: {
        heading: 'Your trial ends in 3 days',
        description: 'Choose a plan to keep your projects and history.',
        icon: 'heroicon-sparkles',
        eyebrow: 'Billing',
        alignment: 'center',
        width: 'md',
    },
    render: (props) => (
        <Modal {...props} trigger={<Button>Open</Button>}>
            <div className="fi-modal-footer">
                <Button>Choose a plan</Button>
                <Button color="gray">Remind me later</Button>
            </div>
        </Modal>
    ),
}

function ConfirmationDemo({ fails }: { fails: boolean }) {
    const [status, setStatus] = useState('Draft')

    return (
        <div className="story-row">
            <Confirmation
                heading={
                    fails ? 'Archive workspace?' : 'Publish this revision?'
                }
                description={
                    fails
                        ? 'Projects become read-only until the workspace is restored.'
                        : 'Everyone in the workspace will see it.'
                }
                color={fails ? 'danger' : 'primary'}
                trigger={
                    <Button color={fails ? 'danger' : 'primary'}>Open</Button>
                }
                cancelLabel="Cancel"
                confirmLabel={fails ? 'Archive' : 'Publish'}
                action={async () => {
                    await delay(800)
                    if (fails)
                        throw new Error(
                            'Move the 3 active projects before archiving.',
                        )
                    setStatus('Published')
                }}
            />
            <span role="status">{status}</span>
        </div>
    )
}

/** `Confirmation` keeps its button pending until the operation finishes. */
export const ConfirmationDialog: Story = {
    render: () => <ConfirmationDemo fails={false} />,
}

/** A failed operation keeps the dialog open with its message. */
export const FailedConfirmation: Story = {
    render: () => <ConfirmationDemo fails />,
    play: async (context) => {
        await openModal(context)
        const { userEvent, canvasElement } = context
        const confirm = await within(
            canvasElement.ownerDocument.body,
        ).findByRole('button', { name: 'Archive' })
        await userEvent.click(confirm)
    },
}

/**
 * `unsavedChangesAlert()` asks before closing or leaving the page discards
 * the draft. Leaving the page uses the browser's own dialog.
 */
export const UnsavedChanges: Story = {
    render: () => (
        <SchemaStory
            schema={[
                button(
                    'Open',
                    { actionName: 'rename', surface: 'modal' },
                    {
                        key: 'actions.rename',
                        surfaces: {
                            modal: {
                                key: 'modal',
                                applyForm: 'editor',
                                unsavedChangesAlert: true,
                                props: {
                                    heading: 'Rename project',
                                    description: null,
                                    submitActionLabel: 'Save',
                                    cancelActionLabel: 'Cancel',
                                },
                                content: {
                                    schema: [
                                        form(
                                            [textInput('name', 'Project name')],
                                            { name: 'Atlas' },
                                            {
                                                key: 'editor',
                                                submitActionLabel: null,
                                            },
                                        ),
                                        slot('footer', [
                                            button('Save', {
                                                submit: 'editor',
                                            }),
                                            button('Cancel', {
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
    ),
    play: async (context) => {
        await openModal(context)
        const { userEvent, canvasElement } = context
        const body = within(canvasElement.ownerDocument.body)
        const name = await body.findByRole('textbox', { name: 'Project name' })
        await userEvent.clear(name)
        await userEvent.type(name, 'Atlas v2')
        await userEvent.click(body.getByRole('button', { name: 'Cancel' }))
    },
}
