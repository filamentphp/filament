import type { FileUploadFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { textControls } from './support/layout'
import { component, fileUploadProps, form, SchemaStory } from './support/schema'
import { rejectWith } from './support/server'

const upload = (
    name: string,
    label: string,
    props: Partial<FileUploadFieldProps> = {},
) => component('file-upload', fileUploadProps(name, label, props))

const meta = {
    title: 'Fields/File upload',
    args: fileUploadProps('attachments', 'Attachments', {
        multiple: true,
        maxFiles: 5,
        acceptedFileTypes: ['application/pdf', 'image/*'],
        helperText: 'PDFs and images, up to 12 MB each.',
    }),
    argTypes: {
        ...textControls('helperText', 'placeholder'),
        panelLayout: { control: 'inline-radio', options: [null, 'grid'] },
    },
    render: (props) => (
        <SchemaStory
            schema={[
                form([component('file-upload', props)], { attachments: [] }),
            ]}
        />
    ),
} satisfies Meta<FileUploadFieldProps>

export default meta
type Story = StoryObj<typeof meta>

/**
 * The drop zone. Stories have no upload endpoint, so choosing a file shows the
 * failed upload state.
 */
export const Playground: Story = {}

export const Layouts: Story = {
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        upload('contract', 'Contract', {
                            acceptedFileTypes: ['application/pdf'],
                            placeholder:
                                'Drop the signed contract here, or browse',
                        }),
                        upload('gallery', 'Gallery', {
                            multiple: true,
                            maxFiles: 12,
                            panelLayout: 'grid',
                            reorderable: true,
                            acceptedFileTypes: ['image/*'],
                        }),
                        upload('avatar', 'Avatar', {
                            avatar: true,
                            acceptedFileTypes: ['image/*'],
                            image: {
                                imageEditor: true,
                                circleCropper: true,
                                editableSvgs: false,
                                orientImagesFromExif: true,
                                imageAspectRatio: 1,
                                automaticallyCropImagesToAspectRatio: true,
                                automaticallyOpenImageEditorForAspectRatio: false,
                                imageEditorAspectRatioOptions: [1],
                                automaticallyResizeImagesMode: 'cover',
                                automaticallyResizeImagesToWidth: 512,
                                automaticallyResizeImagesToHeight: 512,
                                automaticallyUpscaleImagesWhenResizing: false,
                                imageEditorEmptyFillColor: null,
                            },
                        }),
                    ],
                    { contract: null, gallery: [], avatar: null },
                ),
            ]}
        />
    ),
}

export const States: Story = {
    parameters: {
        server: rejectWith({
            invoice: 'Attach the invoice before submitting.',
        }),
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        upload('invoice', 'Invoice', { required: true }),
                        upload('locked', 'Locked attachments', {
                            disabled: true,
                            multiple: true,
                        }),
                    ],
                    { invoice: null, locked: [] },
                ),
            ]}
        />
    ),
    play: async ({ canvas, userEvent }) => {
        await userEvent.click(canvas.getByRole('button', { name: 'Save' }))
    },
}
