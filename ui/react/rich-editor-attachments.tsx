import type { Editor } from '@tiptap/core'
import { closeHistory } from '@tiptap/pm/history'
import { Fragment, Slice } from '@tiptap/pm/model'
import {
    Plugin,
    PluginKey,
    type Selection,
    TextSelection,
} from '@tiptap/pm/state'
import {
    createFileInputController,
    FileInput,
    formatFileSize,
} from '@ui-sdk/react/file-input'
import { useLayoutEffect, useMemo, useRef, useState } from 'react'

import type { RichEditorFieldProps } from '../core/contract'
import { mediaKind } from '../core/upload'
import { Button } from './button'
import { imagePreviews, isImageId, selectedImage } from './rich-editor-image'
import { useTranslations } from './translations'
import { useUpload, useUploadTarget } from './upload'

// A drop has an insertion point, never a selection to replace.
type Target = Selection | number
const attachment = new PluginKey<Target | null>('attachment')

export function attachmentSelection() {
    return new Plugin({
        key: attachment,
        state: {
            init: (): Target | null => null,
            apply(transaction, selection) {
                const next = transaction.getMeta(attachment)
                if (next !== undefined) return next
                if (selection === null || !transaction.docChanged)
                    return selection
                if (typeof selection === 'number') {
                    const drop = transaction.mapping.mapResult(selection)
                    return drop.deletedAcross ? null : drop.pos
                }
                const start = transaction.mapping.mapResult(selection.from)
                if (start.deletedAcross || (!selection.empty && start.deleted))
                    return null

                let mapped: Selection
                if (selection instanceof TextSelection && !selection.empty) {
                    // Map both edges inward so newly typed neighbors stay outside the replacement.
                    const end = transaction.mapping.mapResult(selection.to, -1)
                    if (end.deleted || start.pos >= end.pos) return null
                    const from = transaction.doc.resolve(start.pos)
                    const to = transaction.doc.resolve(end.pos)
                    if (!from.parent.inlineContent || !to.parent.inlineContent)
                        return null
                    mapped =
                        selection.anchor === selection.from
                            ? new TextSelection(from, to)
                            : new TextSelection(to, from)
                } else {
                    mapped = selection.map(transaction.doc, transaction.mapping)
                }

                const image = selectedImage(selection)
                if (selectedImage(mapped)?.attrs.id !== image?.attrs.id)
                    return null
                if (
                    !selection.empty &&
                    !image &&
                    !selection.content().eq(mapped.content())
                )
                    return null
                return mapped
            },
        },
    })
}

function insertImages(editor: Editor, selection: Target, references: string[]) {
    const original =
        typeof selection === 'number' ? undefined : selectedImage(selection)
    const images = references.map((id, index) =>
        editor.schema.nodes.image.create(
            { ...(index === 0 && original?.attrs), id },
            null,
            index === 0 ? original?.marks : undefined,
        ),
    )
    const { tr } = editor.state
    const slice = new Slice(Fragment.from(images), 0, 0)
    if (typeof selection === 'number')
        tr.replaceRange(selection, selection, slice)
    else if (tr.selection.eq(selection)) tr.replaceSelection(slice)
    else tr.replaceRange(selection.from, selection.to, slice)
    editor.view.dispatch(closeHistory(tr).setMeta(attachment, null))
}

interface Batch {
    files: File[]
    references: string[]
}

export function useAttachments(
    editor: Editor | null,
    componentKey: string,
    settings: RichEditorFieldProps['fileAttachments'],
    editable: boolean,
    canPaste: React.RefObject<boolean>,
) {
    const t = useTranslations()
    const [controller] = useState(createFileInputController)
    const [rejection, setRejection] = useState('')
    const [name, setName] = useState('')
    const batch = useRef<Batch | null>(null)
    const { methodsUrl } = useUploadTarget(componentKey)
    const available = !!settings?.enabled && !!methodsUrl
    const transfer = useUpload({
        componentKey,
        disabled: !editable || !available,
        direct: settings?.direct,
        chunkSize: settings?.chunkSize,
        onUploaded(file) {
            const pending = batch.current
            if (!pending || !editor || editor.isDestroyed || !editor.isEditable)
                return
            const selection = attachment.getState(editor.state)
            if (selection == null) return
            if (
                !isImageId(file.reference) ||
                mediaKind(file.mimeType) !== 'image'
            ) {
                setRejection(
                    t('filament-forms::components.file_upload.errors.rejected'),
                )
                return
            }
            pending.references.push(file.reference)
            const next = pending.files[pending.references.length]
            if (next) {
                setName(next.name)
                void transfer.upload(next)
                return
            }
            batch.current = null
            insertImages(editor, selection, pending.references)
        },
    })
    const busy = transfer.status === 'uploading' || transfer.status === 'failed'
    const disabled = transfer.disabled || busy
    useLayoutEffect(() => {
        canPaste.current = !transfer.disabled
        if (!busy) batch.current = null
        if (busy && editor && attachment.getState(editor.state) == null)
            transfer.cancel()
    })

    function choose(files?: FileList, position?: number) {
        if (!editor || !editor.isEditable || disabled) return
        const { selection, tr } = editor.state
        editor.view.dispatch(tr.setMeta(attachment, position ?? selection))
        if (files) controller.addFiles(files)
        else controller.open()
    }

    // A refreshed field can apply a different access policy to the same image IDs.
    const resolve = useMemo(
        () => imagePreviews(transfer.resolve),
        [transfer.resolve, settings],
    )
    const images = {
        resolve:
            methodsUrl && settings && (available || !settings.previews)
                ? resolve
                : undefined,
        previews: settings?.previews,
        resizable: editable && !!settings?.resizableImages,
    }
    if (!available) return { images }
    const minSize = settings.minSize === null ? 1 : settings.minSize * 1024
    const maxSize = settings.maxSize * 1024
    const error = transfer.error
    let message = rejection
    if (error) {
        if (error.csrfTokenMismatch || error.status === 401)
            message = t('filament-forms::components.file_upload.errors.expired')
        else if (error.status === 413)
            message = t(
                'filament-forms::components.file_upload.errors.too_large',
                {
                    size: formatFileSize(maxSize),
                },
            )
        else if (error.status === 429)
            message = t(
                'filament-forms::components.file_upload.errors.too_many_uploads',
            )
        else if (error.status === 0)
            message = t(
                'filament-forms::components.file_upload.errors.connection',
            )
        else
            message = t(
                'filament-forms::components.file_upload.errors.rejected',
            )
    }

    return {
        images,
        picker: { choose, disabled },
        control: editable && (
            <>
                <FileInput
                    controller={controller}
                    disabled={disabled}
                    value={[]}
                    multiple
                    accept={settings.acceptedFileTypes}
                    minSize={minSize}
                    maxSize={maxSize}
                    announcement={() => null}
                    onReject={([rejected]) =>
                        setRejection(
                            rejected.reasons.includes('file-too-small')
                                ? t(
                                      'filament-forms::components.file_upload.errors.too_small',
                                      { size: formatFileSize(minSize) },
                                  )
                                : t(
                                      'filament-forms::components.file_upload.errors.invalid',
                                      {
                                          types: settings.acceptedFileTypes.join(
                                              ` ${t('filament-forms::components.file_upload.or')} `,
                                          ),
                                          limit: formatFileSize(maxSize),
                                      },
                                  ),
                        )
                    }
                    onValueChange={(files, details) => {
                        if (
                            disabled ||
                            !files.length ||
                            details.rejected.length ||
                            !editor ||
                            attachment.getState(editor.state) == null
                        )
                            return
                        setRejection('')
                        setName(files[0].name)
                        batch.current = { files, references: [] }
                        void transfer.upload(files[0])
                    }}
                />
                {(message || busy) && (
                    <div className="fi-fo-rich-editor-upload">
                        {message ? (
                            <span role="alert">{message}</span>
                        ) : (
                            <span role="status">
                                {settings.uploadingFileMessage}{' '}
                                <bdi>{name}</bdi> {transfer.progress}%
                            </span>
                        )}
                        {transfer.retry && (
                            <Button
                                type="button"
                                size="xs"
                                variant="outlined"
                                disabled={transfer.disabled}
                                onClick={() => void transfer.retry?.()}
                            >
                                {t(
                                    'filament-forms::components.file_upload.actions.retry.label',
                                )}
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="xs"
                            color="gray"
                            variant="outlined"
                            onClick={() => {
                                setRejection('')
                                transfer.cancel()
                            }}
                        >
                            {t(
                                message
                                    ? 'filament-forms::components.file_upload.actions.dismiss.label'
                                    : 'filament-forms::components.file_upload.actions.cancel.label',
                            )}
                        </Button>
                    </div>
                )}
            </>
        ),
    }
}
